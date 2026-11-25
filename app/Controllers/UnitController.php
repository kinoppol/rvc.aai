<?php

declare(strict_types=1);

namespace App\Controllers;

use App\AI\AiUnavailableException;
use App\AI\Drafter;
use App\AI\UnitKnowledge;
use App\Auth\Auth;
use App\Domain\AssignmentRepository;
use App\Domain\CourseRepository;
use App\Domain\ProctorRepository;
use App\Domain\QuizRepository;
use App\Domain\UnitRepository;
use App\Support\Csrf;
use App\Support\OccupationStandard;
use App\Support\UnitPlanFields;
use App\Support\Flash;
use App\Support\Paths;
use App\Support\Thai;
use App\Support\Url;
use App\Support\View;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Log\LoggerInterface;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpNotFoundException;
use Throwable;

/**
 * CRUD สำหรับหน่วยการเรียนและส่วนเนื้อหาภายในหน่วย
 * ครูเจ้าของรายวิชาเท่านั้นที่แก้ไขได้
 */
final class UnitController
{
    private const PDF_MIME = ['application/pdf'];
    private const MAX_PDF_BYTES = 30 * 1024 * 1024;

    public function __construct(
        private readonly View $view,
        private readonly CourseRepository $courses,
        private readonly UnitRepository $units,
        private readonly AssignmentRepository $assignments,
        private readonly QuizRepository $quizzes,
        private readonly Drafter $drafter,
        private readonly LoggerInterface $logger,
        private readonly UnitKnowledge $knowledge,
        private readonly Auth $auth,
        private readonly ProctorRepository $proctor,
    ) {
    }

    /** แบบฟอร์มสร้าง/แก้ไขหน่วยการเรียน */
    /**
     * เลขหน่วยและหน่วยก่อนหน้า/ถัดไปตามลำดับในรายวิชา (หน่วยสอบไม่นับเลข แสดงเป็นชื่อสอบแทน)
     *
     * @return array{label:string, pos:int, total:int, lessons:int, prev:?array, next:?array}
     */
    private function unitNav(int $courseId, int $unitId): array
    {
        $list = [];
        $no = 0;
        foreach ($this->units->forCourse($courseId) as $u) {
            $exam = UnitRepository::isExam($u);
            $list[] = [
                'id' => (int) $u['id'],
                'title' => (string) $u['title'],
                'label' => $exam ? UnitRepository::KINDS[$u['kind']] : 'หน่วยที่ ' . ++$no,
                'exam' => $exam,
            ];
        }
        $at = (int) array_search($unitId, array_column($list, 'id'), true);

        return [
            'label' => $list[$at]['label'] ?? '',
            'pos' => $at + 1,
            'total' => count($list),
            'lessons' => $no,
            'prev' => $list[$at - 1] ?? null,
            'next' => $list[$at + 1] ?? null,
        ];
    }

    public function edit(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');
        $courseId = (int) $args['courseId'];
        $course = $this->requireOwnedCourse($request, $courseId, (int) $user['id']);

        $unitId = isset($args['id']) ? (int) $args['id'] : 0;
        $unit = $unitId > 0 ? $this->units->find($unitId) : null;

        if ($unitId > 0 && ($unit === null || (int) $unit['course_id'] !== $courseId)) {
            throw new HttpNotFoundException($request, 'ไม่พบหน่วยการเรียนนี้');
        }

        $sections = $unit ? $this->units->sectionsFor($unitId) : [];

        // ประเภทหน่วย: ของเดิมตามที่บันทึกไว้ · หน่วยใหม่ตาม ?kind= (ปุ่ม "เพิ่มหน่วยสอบ")
        $kind = (string) ($unit['kind'] ?? $request->getQueryParams()['kind'] ?? 'lesson');
        if (!array_key_exists($kind, UnitRepository::KINDS)) {
            $kind = 'lesson';
        }
        $quizzes = $unit ? $this->quizzes->forUnit($unitId) : [];
        $hasReport = $unit !== null && $kind === 'lesson';

        return $this->view->render($response, 'courses/unit-edit', [
            'page' => 'courses',
            'unitNav' => $unit ? $this->unitNav($courseId, $unitId) : null,
            'planReady' => $this->units->planReady(),
            'stdRef' => UnitPlanFields::decode($unit['standard_ref'] ?? null),
            // มาตรฐานอาชีพ/กลุ่มอาชีพของรายวิชา — มีอย่างใดอย่างหนึ่งจึงให้ AI วิเคราะห์อ้างอิงมาตรฐานของหน่วยได้
            'occupation' => OccupationStandard::decode($course['occupation_standard'] ?? null),
            'careerGroup' => trim((string) ($course['career_group'] ?? '')),
            'ai' => $this->drafter->picker((int) $request->getAttribute('user')['id']),
            'course' => $course,
            'unit' => $unit,
            'kind' => $kind,
            'isExam' => $kind !== 'lesson',
            // ซ้อมสอบในโหมดคุมสอบ (หน่วยสอบเท่านั้น · มีหลังรัน migration 000142)
            'practice' => $unit && $kind !== 'lesson' && array_key_exists('practice_until', $unit)
                ? ['until' => $this->proctor->practiceUntil($unit), 'minutes' => ProctorRepository::PRACTICE_MINUTES]
                : null,
            'kinds' => UnitRepository::KINDS,
            'sections' => $sections,
            // สถานะข้อความของ PDF แต่ละไฟล์ (พร้อมให้ AI ใช้ / รอ OCR / กำลังอ่าน / อ่านไม่ได้)
            'pdfStatus' => array_column(array_map(
                fn (array $s): array => ['id' => (int) $s['id']] + $this->knowledge->prepare($s),
                array_values(array_filter($sections, static fn (array $s): bool => $s['type'] === 'pdf'))
            ), null, 'id'),
            'pretests' => array_values(array_filter($quizzes, static fn (array $q): bool => $q['kind'] === 'pretest')),
            'posttests' => array_values(array_filter($quizzes, static fn (array $q): bool => $q['kind'] !== 'pretest')),
            'assignments' => $unit ? $this->assignments->forUnit($unitId) : [],
            'drafted' => $this->pullDraft($unitId),
            'report' => $hasReport ? $this->units->report($unitId) : null,
            'learnerSummary' => $hasReport ? $this->learnerSummary($unitId, $course) : '',
        ]);
    }

    /**
     * ส่งออกเนื้อหาทั้งหน่วย (บทนำ · ส่วนเนื้อหา · ใบงาน) เป็นไฟล์ Markdown
     * ให้ครูนำไปสร้างงานนำเสนอต่อ — คั่นแต่ละหัวข้อด้วย --- ซึ่งเครื่องมือสร้างสไลด์ส่วนใหญ่ถือเป็นการขึ้นสไลด์ใหม่
     */
    public function exportMarkdown(Request $request, Response $response, array $args): Response
    {
        [$course, $unit] = $this->ownedUnit($request, $args);
        $unitId = (int) $unit['id'];
        $isExam = UnitRepository::isExam($unit);

        // ลำดับหน่วยนับเฉพาะหน่วยการเรียน (หน่วยสอบไม่มีเลขหน่วย)
        $no = 0;
        foreach ($this->units->forCourse((int) $course['id']) as $u) {
            if (!UnitRepository::isExam($u)) {
                $no++;
            }
            if ((int) $u['id'] === $unitId) {
                break;
            }
        }

        $md = [];
        $md[] = '# ' . ($isExam ? '' : "หน่วยที่ $no ") . self::mdLine((string) $unit['title']);
        $md[] = '';
        $md[] = self::mdLine(trim($course['code'] . ' ' . $course['name']));

        $intro = $isExam
            ? ['คำชี้แจงการสอบ' => $unit['key_content']]
            : ['สาระสำคัญ' => $unit['key_content'], 'วัตถุประสงค์การเรียนรู้' => $unit['objectives'], 'สมรรถนะประจำหน่วย' => $unit['competencies']];
        foreach ($intro as $label => $text) {
            $text = trim((string) $text);
            if ($text !== '') {
                // จุดประสงค์/สมรรถนะเก็บบรรทัดละข้อ — ทำเป็นรายการ ไม่อย่างนั้น Markdown จะรวมเป็นย่อหน้าเดียว
                array_push($md, '', '---', '', "## $label", '', $label === 'สาระสำคัญ' || $isExam ? $text : self::mdList($text));
            }
        }

        if (!$isExam) {
            foreach ($this->units->sectionsFor($unitId) as $i => $s) {
                $title = self::mdLine((string) $s['title']) ?: 'เนื้อหาส่วนที่ ' . ($i + 1);
                array_push($md, '', '---', '', '## ' . $title, '');
                if ($s['type'] === 'video') {
                    $md[] = 'วีดิโอ: <' . $s['video_url'] . '>';
                } elseif ($s['type'] === 'pdf') {
                    $md[] = 'เอกสาร PDF: ' . self::mdLine((string) ($s['file_name'] ?? basename((string) $s['file_path'])));
                } else {
                    $md[] = trim((string) $s['content']);
                }
            }

            foreach ($this->assignments->forUnit($unitId) as $i => $a) {
                array_push($md, '', '---', '', '## ใบงานที่ ' . ($i + 1) . ' ' . self::mdLine((string) $a['title']), '');
                $meta = 'คะแนนเต็ม ' . (float) $a['max_score'] . ' คะแนน';
                if ($a['due_at']) {
                    $meta .= ' · กำหนดส่ง ' . Thai::dateTime($a['due_at']);
                }
                $md[] = '*' . $meta . '*';
                $description = trim((string) ($a['description'] ?? ''));
                if ($description !== '') {
                    array_push($md, '', $description);
                }
            }
        }

        $body = preg_replace("/\r\n?/", "\n", implode("\n", $md)) . "\n";
        $name = preg_replace('/[\\\\\/:*?"<>|\s]+/u', '_', ($isExam ? '' : "หน่วยที่{$no}-") . $unit['title']);
        $response->getBody()->write($body);

        return $response
            ->withHeader('Content-Type', 'text/markdown; charset=utf-8')
            ->withHeader('Content-Disposition', "attachment; filename*=UTF-8''" . rawurlencode(mb_substr($name, 0, 80) . '.md'));
    }

    /** ข้อความบรรทัดเดียวสำหรับหัวข้อ Markdown (ตัดการขึ้นบรรทัดใหม่ออก) */
    private static function mdLine(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /** ข้อความบรรทัดละข้อ → รายการ Markdown (บรรทัดที่ขึ้นต้นด้วยเลขข้อหรือ -/* อยู่แล้วคงไว้) */
    private static function mdList(string $text): string
    {
        $lines = array_filter(array_map('trim', preg_split('/\R/u', $text)), static fn (string $l): bool => $l !== '');

        return implode("\n", array_map(
            static fn (string $l): string => preg_match('/^([-*+]|\d+[.)])\s/u', $l) ? $l : '- ' . ltrim($l, '•· '),
            $lines
        ));
    }

    /** บันทึกหลังการจัดการเรียนรู้ของหน่วย (ข้อ 9 ในแผนการสอน) */
    /**
     * POST /courses/{c}/units/{id}/practice — เปิด/ปิดช่วงซ้อมสอบของหน่วยสอบ
     *   do=open = เปิดให้ซ้อม PRACTICE_MINUTES นาทีนับจากตอนนี้ (กดซ้ำ = ต่อเวลาใหม่) · do=close = ปิดทันที
     */
    public function practice(Request $request, Response $response, array $args): Response
    {
        [, $unit] = $this->ownedUnit($request, $args);
        $courseId = (int) $args['courseId'];
        $unitId = (int) $unit['id'];
        if (!UnitRepository::isExam($unit) || !array_key_exists('practice_until', $unit)) {
            throw new HttpNotFoundException($request, 'ซ้อมสอบได้เฉพาะหน่วยสอบกลางภาค/ปลายภาค');
        }

        $data = (array) $request->getParsedBody();
        if (!Csrf::check($data['_token'] ?? null)) {
            Flash::error('เซสชันหมดอายุ กรุณาลองใหม่อีกครั้ง');

            return $this->redirectToUnit($response, $courseId, $unitId, '#practice');
        }

        if (($data['do'] ?? '') === 'close') {
            $this->proctor->closePractice($unitId);
            $this->auth->log('unit.practice_close', 'unit#' . $unitId);
            Flash::success('ปิดช่วงซ้อมสอบแล้ว');
        } else {
            $this->proctor->openPractice($unitId);
            $this->auth->log('unit.practice_open', 'unit#' . $unitId);
            Flash::success(sprintf('เปิดให้ซ้อมสอบ %d นาที ถึงเวลา %s น. · นักเรียนกดปุ่ม "ซ้อมสอบ" ในหน้า%sได้',
                ProctorRepository::PRACTICE_MINUTES, date('H:i', time() + ProctorRepository::PRACTICE_MINUTES * 60), $unit['title']));
        }

        return $this->redirectToUnit($response, $courseId, $unitId, '#practice');
    }

    public function saveReport(Request $request, Response $response, array $args): Response
    {
        [, $unit] = $this->ownedUnit($request, $args);
        $courseId = (int) $args['courseId'];
        $unitId = (int) $unit['id'];
        if (UnitRepository::isExam($unit)) {
            throw new HttpNotFoundException($request, 'หน่วยสอบไม่มีบันทึกหลังสอน');
        }

        $data = (array) $request->getParsedBody();
        if (!Csrf::check($data['_token'] ?? null)) {
            Flash::error('เซสชันหมดอายุ กรุณาลองใหม่อีกครั้ง');

            return $this->redirectToUnit($response, $courseId, $unitId);
        }

        $text = static fn (string $key): ?string => mb_substr(trim((string) ($data[$key] ?? '')), 0, 5000) ?: null;
        $date = (string) ($data['recorded_on'] ?? '');
        $valid = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1
            && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4));

        $report = [
            'plan_result' => $text('plan_result'),
            'learner_result' => $text('learner_result'),
            'problems' => $text('problems'),
            'recorded_on' => $valid ? $date : date('Y-m-d'),
        ];
        if ($report['plan_result'] === null && $report['learner_result'] === null && $report['problems'] === null) {
            Flash::error('กรุณากรอกบันทึกหลังสอนอย่างน้อยหนึ่งข้อ');

            return $this->redirectToUnit($response, $courseId, $unitId, '#report-form');
        }

        try {
            $this->units->saveReport($unitId, (int) $request->getAttribute('user')['id'], $report);
        } catch (Throwable $e) {
            $this->logger->error('บันทึกหลังสอนไม่สำเร็จ', ['unit' => $unitId, 'error' => $e->getMessage()]);
            Flash::error('บันทึกไม่สำเร็จ — ผู้ดูแลระบบอาจยังไม่ได้อัปเดตฐานข้อมูล (ไมเกรชัน 000127)');

            return $this->redirectToUnit($response, $courseId, $unitId, '#report');
        }
        Flash::success('บันทึกหลังการจัดการเรียนรู้แล้ว · จะพิมพ์ลงข้อ 9 ของแผนการสอน');

        return $this->redirectToUnit($response, $courseId, $unitId, '#report');
    }

    /** ข้อความสรุปผลแบบทดสอบของหน่วย ให้ครูกดใส่ลงข้อ 9.2 ได้ · ยังไม่มีใครทำแบบทดสอบ = '' */
    private function learnerSummary(int $unitId, array $course): string
    {
        $threshold = (float) $course['pass_threshold'];
        $s = $this->units->quizSummary($unitId, (int) $course['id'], $threshold);
        $pct = static fn (float $n): string => rtrim(rtrim(number_format($n, 1, '.', ''), '0'), '.');
        $out = [];

        if ($s['post'] !== null) {
            $post = $s['post'];
            $out[] = sprintf(
                'ผู้เรียน%s ทำแบบทดสอบหลังเรียน %d คน คะแนนเฉลี่ยร้อยละ %s ผ่านเกณฑ์ร้อยละ %s จำนวน %d คน (ร้อยละ %s)',
                $s['enrolled'] > 0 ? ' ' . $s['enrolled'] . ' คน' : '',
                $post['count'],
                $pct($post['avg']),
                $pct($threshold),
                $post['passed'],
                $pct($post['passed'] / $post['count'] * 100)
            );
        }
        if ($s['pre'] !== null) {
            $line = sprintf('คะแนนเฉลี่ยก่อนเรียนร้อยละ %s', $pct($s['pre']['avg']));
            if ($s['post'] !== null) {
                $diff = $s['post']['avg'] - $s['pre']['avg'];
                $line .= abs($diff) < 0.05 ? ' เท่ากับหลังเรียน'
                    : sprintf(' หลังเรียน%sขึ้นร้อยละ %s', $diff > 0 ? 'เพิ่ม' : 'ลด', $pct(abs($diff)));
            }
            $out[] = $line;
        }

        return $out === [] ? '' : implode("\n", $out);
    }

    /** บันทึกหน่วยการเรียน (สร้างหรือแก้ไข) */
    public function save(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');
        $courseId = (int) $args['courseId'];
        $this->requireOwnedCourse($request, $courseId, (int) $user['id']);

        $data = (array) $request->getParsedBody();
        if (!Csrf::check($data['_token'] ?? null)) {
            Flash::error('เซสชันหมดอายุ กรุณาลองใหม่อีกครั้ง');

            return $this->redirectToCourse($response, $courseId);
        }

        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            Flash::error('กรุณากรอกชื่อหน่วยการเรียน');

            return $this->redirectToCourse($response, $courseId);
        }

        $kind = (string) ($data['kind'] ?? 'lesson');
        $fields = [
            'title'        => $title,
            'kind'         => array_key_exists($kind, UnitRepository::KINDS) ? $kind : 'lesson',
            'key_content'  => trim((string) ($data['key_content'] ?? '')) ?: null,
            'objectives'   => trim((string) ($data['objectives'] ?? '')) ?: null,
            'competencies' => trim((string) ($data['competencies'] ?? '')) ?: null,
            'review_status' => ($data['action'] ?? '') === 'publish' ? 'published' : 'draft',
        ];
        // ผลลัพธ์การเรียนรู้/อ้างอิงมาตรฐานของหน่วย (แผนการสอน 2567 ข้อ 1–2) — บันทึกเมื่อมีคอลัมน์แล้วและฟอร์มส่งมา
        if ($this->units->planReady() && isset($data['plan_present'])) {
            $fields['learning_outcome'] = trim((string) ($data['learning_outcome'] ?? '')) ?: null;
            $fields['standard_ref'] = UnitPlanFields::fromPost($data);
        }
        // หน่วยสอบใช้ 1 สัปดาห์เสมอ · หน่วยการเรียนเว้นว่าง = แผนการสอนแบ่งให้เอง
        $weeks = (int) ($data['weeks'] ?? 0);
        $fields['weeks'] = $fields['kind'] === 'lesson' && $weeks > 0 ? min(30, $weeks) : null;

        $unitId = (int) ($args['id'] ?? 0);
        if ($unitId > 0) {
            $unit = $this->units->find($unitId);
            if ($unit === null || (int) $unit['course_id'] !== $courseId) {
                throw new HttpNotFoundException($request, 'ไม่พบหน่วยการเรียนนี้');
            }
            if ($fields['review_status'] === 'published' && $unit['published_at'] === null) {
                $fields['published_at'] = date('Y-m-d H:i:s');
            }
            $this->units->update($unitId, $fields);
            Flash::success('บันทึก' . UnitRepository::KINDS[$fields['kind']] . 'แล้ว');
        } else {
            $unitId = $this->units->create($fields + [
                'course_id'  => $courseId,
                'sort_order' => $this->units->nextSortOrder($courseId),
                'source'     => 'manual',
                'created_by' => (int) $user['id'],
                'published_at' => $fields['review_status'] === 'published' ? date('Y-m-d H:i:s') : null,
            ]);
            Flash::success('เพิ่ม' . UnitRepository::KINDS[$fields['kind']] . 'แล้ว');
        }

        return $this->redirectToUnit($response, $courseId, $unitId);
    }

    /** เพิ่มส่วนเนื้อหา (text / video / pdf) ลงในหน่วย */
    public function addSection(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');
        $courseId = (int) $args['courseId'];
        $unitId = (int) $args['id'];
        $this->requireOwnedCourse($request, $courseId, (int) $user['id']);

        $unit = $this->units->find($unitId);
        if ($unit === null || (int) $unit['course_id'] !== $courseId) {
            throw new HttpNotFoundException($request, 'ไม่พบหน่วยการเรียนนี้');
        }

        $data = (array) $request->getParsedBody();
        if (!Csrf::check($data['_token'] ?? null)) {
            Flash::error('เซสชันหมดอายุ');

            return $this->redirectToUnit($response, $courseId, $unitId);
        }

        $type = in_array($data['type'] ?? '', ['text', 'video', 'pdf'], true) ? $data['type'] : 'text';
        $title = trim((string) ($data['title'] ?? ''));

        $sectionData = [
            'unit_id'    => $unitId,
            'type'       => $type,
            'title'      => $title !== '' ? $title : match($type) {
                'text'  => 'เนื้อหา',
                'video' => 'วีดิโอ',
                'pdf'   => 'เอกสาร PDF',
            },
            'sort_order' => $this->units->nextSectionSortOrder($unitId),
        ];

        if ($type === 'text') {
            $sectionData['content'] = trim((string) ($data['content'] ?? '')) ?: null;
            $this->units->createSection($sectionData);
            Flash::success('เพิ่มส่วนเนื้อหาแล้ว');
        } elseif ($type === 'video') {
            $url = trim((string) ($data['video_url'] ?? ''));
            if ($url === '') {
                Flash::error('กรุณากรอก URL วีดิโอ');

                return $this->redirectToUnit($response, $courseId, $unitId);
            }
            $sectionData['video_url'] = $url;
            $this->units->createSection($sectionData);
            Flash::success('เพิ่มส่วนวีดิโอแล้ว');
        } elseif ($type === 'pdf') {
            $files = $request->getUploadedFiles();
            $file = $files['pdf_file'] ?? null;

            if (!$file instanceof UploadedFileInterface || $file->getError() === UPLOAD_ERR_NO_FILE) {
                Flash::error('กรุณาเลือกไฟล์ PDF');

                return $this->redirectToUnit($response, $courseId, $unitId);
            }
            if ($file->getError() !== UPLOAD_ERR_OK) {
                Flash::error('อัปโหลดไฟล์ไม่สำเร็จ');

                return $this->redirectToUnit($response, $courseId, $unitId);
            }
            if ($file->getSize() > self::MAX_PDF_BYTES) {
                Flash::error('ไฟล์ใหญ่เกิน 30 MB');

                return $this->redirectToUnit($response, $courseId, $unitId);
            }
            $mime = (string) $file->getClientMediaType();
            $ext = strtolower(pathinfo((string) $file->getClientFilename(), PATHINFO_EXTENSION));
            if (!in_array($mime, self::PDF_MIME, true) && $ext !== 'pdf') {
                Flash::error('รองรับเฉพาะไฟล์ PDF');

                return $this->redirectToUnit($response, $courseId, $unitId);
            }

            $dir = Paths::storage('uploads/units/' . $unitId);
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            $stored = bin2hex(random_bytes(8)) . '.pdf';
            $file->moveTo($dir . '/' . $stored);

            $sectionData['file_path'] = 'units/' . $unitId . '/' . $stored;
            $sectionData['file_name'] = mb_substr((string) $file->getClientFilename(), 0, 255);
            $sectionId = $this->units->createSection($sectionData);

            // อ่านข้อความใน PDF ครั้งเดียวตอนนี้ เก็บเป็น .md ให้ผู้ช่วย AI ใช้ออกข้อสอบได้ทันทีโดยไม่ต้องอ่านไฟล์ซ้ำ
            $ready = $this->knowledge->prepare(['id' => $sectionId, 'unit_id' => $unitId] + $sectionData);
            // ไฟล์สแกนไม่ OCR ในคำขอนี้ (ช้า) — หน้าแก้ไขหน่วยจะสั่งอ่านต่อเองแล้วแสดงสถานะที่แถวของไฟล์
            match (true) {
                $ready['ok'] => Flash::success(sprintf('เพิ่มเอกสาร PDF แล้ว · เตรียมข้อความ %s ตัวอักษรให้ผู้ช่วย AI ใช้ออกข้อสอบแล้ว', number_format($ready['chars']))),
                $ready['state'] === 'pending' => Flash::success('เพิ่มเอกสาร PDF แล้ว · ไฟล์นี้เป็นภาพสแกน ระบบกำลังให้ AI อ่านข้อความ (OCR) ดูความคืบหน้าได้ที่แถวของไฟล์'),
                default => Flash::warning('เพิ่มเอกสาร PDF แล้ว แต่ผู้ช่วย AI อ่านข้อความในไฟล์นี้ไม่ได้ (' . $ready['message'] . ') · ถ้าต้องการให้ใช้ออกข้อสอบ ให้เพิ่มเนื้อหาสำคัญเป็นส่วนข้อความ'),
            };
        }

        return $this->redirectToUnit($response, $courseId, $unitId);
    }

    /** สถานะการเตรียมข้อความของ PDF หนึ่งไฟล์ (JSON) — หน้าแก้ไขหน่วยถามซ้ำระหว่าง OCR เพื่อแสดงหน้าที่อ่านถึง */
    public function textStatus(Request $request, Response $response, array $args): Response
    {
        [, $unit] = $this->ownedUnit($request, $args);
        $section = $this->units->findSection((int) $args['sectionId']);
        if ($section === null || (int) $section['unit_id'] !== (int) $unit['id']) {
            return $this->json($response, ['ok' => false, 'error' => 'ไม่พบส่วนเนื้อหานี้'], 404);
        }

        return $this->json($response, $this->knowledge->prepare($section));
    }

    /**
     * ให้ AI อ่าน PDF สแกน (OCR) — หน้าแก้ไขหน่วยเรียกเองเมื่อมีไฟล์รอคิว หรือครูกด "ลองอีกครั้ง" (retry=1)
     * ใช้เวลาหลายนาทีได้ จึงปล่อยล็อกเซสชันก่อน และอ่านต่อจนจบแม้ครูปิดหน้าไปแล้ว
     */
    public function readScan(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');
        [, $unit] = $this->ownedUnit($request, $args);
        $data = (array) $request->getParsedBody();
        if (!Csrf::check($data['_token'] ?? null)) {
            return $this->json($response, ['ok' => false, 'error' => 'เซสชันหมดอายุ กรุณารีเฟรชหน้าแล้วลองใหม่'], 419);
        }
        $section = $this->units->findSection((int) $args['sectionId']);
        if ($section === null || (int) $section['unit_id'] !== (int) $unit['id']) {
            return $this->json($response, ['ok' => false, 'error' => 'ไม่พบส่วนเนื้อหานี้'], 404);
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $result = $this->knowledge->ocr($section, (int) $user['id'], !empty($data['retry']));
        if ($result['state'] === 'failed') {
            $this->logger->warning('OCR ของ PDF ในหน่วยการเรียนไม่สำเร็จ: ' . $result['message'], ['section' => (int) $section['id']]);
        }

        return $this->json($response, $result);
    }

    /** @param array<string,mixed> $body */
    private function json(Response $response, array $body, int $status = 200): Response
    {
        $response->getBody()->write((string) json_encode($body, JSON_UNESCAPED_UNICODE));

        return $response->withHeader('Content-Type', 'application/json; charset=utf-8')->withStatus($status);
    }

    /** ลบส่วนเนื้อหา */
    public function deleteSection(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');
        $courseId = (int) $args['courseId'];
        $unitId = (int) $args['id'];
        $sectionId = (int) $args['sectionId'];
        $this->requireOwnedCourse($request, $courseId, (int) $user['id']);

        $data = (array) $request->getParsedBody();
        if (!Csrf::check($data['_token'] ?? null)) {
            Flash::error('เซสชันหมดอายุ');

            return $this->redirectToUnit($response, $courseId, $unitId);
        }

        $section = $this->units->findSection($sectionId);
        if ($section !== null && (int) $section['unit_id'] === $unitId) {
            $this->units->deleteSection($sectionId);
            $this->knowledge->forget($section);
            Flash::success('ลบส่วนเนื้อหาแล้ว');
        }

        return $this->redirectToUnit($response, $courseId, $unitId);
    }

    /** แก้ไขส่วนเนื้อหาที่บันทึกไว้แล้ว: ชื่อ + เนื้อหา (ข้อความ) หรือ URL (วีดิโอ) · PDF แก้ได้แค่ชื่อ */
    public function updateSection(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');
        $courseId = (int) $args['courseId'];
        $unitId = (int) $args['id'];
        $this->requireOwnedCourse($request, $courseId, (int) $user['id']);

        $data = (array) $request->getParsedBody();
        if (!Csrf::check($data['_token'] ?? null)) {
            Flash::error('เซสชันหมดอายุ');

            return $this->redirectToUnit($response, $courseId, $unitId);
        }

        $section = $this->units->findSection((int) $args['sectionId']);
        if ($section === null || (int) $section['unit_id'] !== $unitId) {
            throw new HttpNotFoundException($request, 'ไม่พบส่วนเนื้อหานี้');
        }

        $title = trim((string) ($data['title'] ?? ''));
        $fields = ['title' => $title !== '' ? $title : (string) $section['title']];
        if ($section['type'] === 'text') {
            $fields['content'] = trim((string) ($data['content'] ?? '')) ?: null;
        } elseif ($section['type'] === 'video') {
            $url = trim((string) ($data['video_url'] ?? ''));
            if ($url === '') {
                Flash::error('กรุณากรอก URL วีดิโอ');

                return $this->redirectToUnit($response, $courseId, $unitId);
            }
            $fields['video_url'] = $url;
        }

        $this->units->updateSection((int) $section['id'], $fields);
        Flash::success('บันทึกการแก้ไข "' . $fields['title'] . '" แล้ว');

        return $this->redirectToUnit($response, $courseId, $unitId);
    }

    /** ให้ผู้ช่วยร่างเนื้อหาของหน่วยนี้เป็นหัวข้อย่อย แล้วพักไว้ให้ครูตรวจก่อนบันทึก */
    public function draftContent(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');
        [$course, $unit] = $this->ownedUnit($request, $args);
        $data = (array) $request->getParsedBody();

        if (!Csrf::check($data['_token'] ?? null)) {
            Flash::error('เซสชันหมดอายุ');

            return $this->redirectToUnit($response, (int) $course['id'], (int) $unit['id']);
        }

        if ((int) ($course['ai_lesson_plan_enabled'] ?? 1) !== 1) {
            throw new HttpForbiddenException($request, 'ผู้ดูแลระบบปิดฟังก์ชัน AI ของรายวิชานี้ไว้');
        }

        // ค่าเริ่มต้น "auto" = ให้ผู้ช่วยแบ่งหัวข้อเองตามเนื้อหา (0 ในสเปก) · ตัวเลขคือครูกำหนดเอง
        $count = ($data['count'] ?? 'auto') === 'auto' ? 0 : max(2, min(10, (int) $data['count']));
        try {
            $sections = $this->draftSections(
                (int) $user['id'],
                $course,
                $unit,
                $count,
                mb_substr(trim((string) ($data['note'] ?? '')), 0, 2000),
                (string) ($data['ai'] ?? '')
            );
        } catch (AiUnavailableException $e) {
            Flash::error($e->getMessage());

            return $this->redirectToUnit($response, (int) $course['id'], (int) $unit['id']);
        } catch (Throwable $e) {
            $this->logger->error('ร่างเนื้อหาหน่วยการเรียนไม่สำเร็จ: ' . $e->getMessage(), [
                'unit_id' => (int) $unit['id'],
            ]);
            Flash::error('ผู้ช่วยร่างเนื้อหาไม่สำเร็จ กรุณาลองใหม่อีกครั้ง');

            return $this->redirectToUnit($response, (int) $course['id'], (int) $unit['id']);
        }

        if ($sections === []) {
            Flash::error('ผู้ช่วยไม่ได้ร่างเนื้อหาออกมา กรุณาลองใหม่อีกครั้ง');

            return $this->redirectToUnit($response, (int) $course['id'], (int) $unit['id']);
        }

        $_SESSION['unit_content_draft'] = ['unit_id' => (int) $unit['id'], 'sections' => $sections];

        return $this->redirectToUnit($response, (int) $course['id'], (int) $unit['id']);
    }

    /**
     * ให้ผู้ช่วยเขียนหัวข้อเนื้อหา (text) ของหน่วยหนึ่ง — ใช้ทั้งการร่างทีละหน่วยในหน้าแก้ไขหน่วย
     * และการร่างทุกหน่วยที่ยังว่างจากหน้ารายวิชา · โยน AiUnavailableException / Throwable ต่อให้ผู้เรียกจัดการ
     *
     * @return list<array{title:string,content:string}>
     */
    private function draftSections(int $userId, array $course, array $unit, int $count, string $note, string $ai): array
    {
        $existing = array_map(
            static fn (array $s): string => (string) $s['title'],
            $this->units->sectionsFor((int) $unit['id'])
        );
        $objects = $this->drafter->objects(
            $userId,
            'คุณเป็นผู้ช่วยครูอาชีวศึกษา เขียนเนื้อหาบทเรียนภาษาไทยที่ใช้สอนได้จริง '
                . 'ตอบกลับเป็น NDJSON หนึ่งหัวข้อต่อหนึ่งบรรทัด',
            [
                'task' => 'unit_content',
                'course_code' => $course['code'],
                'course_name' => $course['name'],
                'unit' => $unit['title'],
                'key_content' => $unit['key_content'],
                'objectives' => $unit['objectives'],
                'existing' => $existing,
                'count' => $count,
                'note' => $note,
            ],
            $count ?: 10,
            $ai
        );

        $sections = [];
        foreach ($objects as $obj) {
            $content = Drafter::text($obj['content'] ?? '');
            if ($content === '') {
                continue;
            }
            $sections[] = [
                'title' => mb_substr(trim((string) ($obj['title'] ?? '')) ?: 'หัวข้อย่อย', 0, 191),
                'content' => mb_substr($content, 0, 20000),
            ];
        }

        return $sections;
    }

    /**
     * ร่างเนื้อหาทุกหน่วยจากหน้ารายวิชา: หน้าเว็บเรียกทีละหน่วยจนครบ (public/assets/js/units-autodraft.js)
     * หน่วยที่มีเนื้อหาแล้ว/หน่วยสอบข้าม · บันทึกหัวข้อที่ร่างลงหน่วยทันที และให้หน่วยเป็น "ฉบับร่าง"
     * นักเรียนจึงยังไม่เห็นจนกว่าครูจะตรวจแล้วกดเผยแพร่เอง · ตอบ JSON
     */
    public function autoDraftContent(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');
        [$course, $unit] = $this->ownedUnit($request, $args);
        $data = (array) $request->getParsedBody();

        if (!Csrf::check($data['_token'] ?? null)) {
            return $this->json($response, ['ok' => false, 'stop' => true, 'error' => 'เซสชันหมดอายุ กรุณารีเฟรชหน้าแล้วลองใหม่'], 419);
        }
        if ((int) ($course['ai_lesson_plan_enabled'] ?? 1) !== 1) {
            return $this->json($response, ['ok' => false, 'stop' => true, 'error' => 'ผู้ดูแลระบบปิดฟังก์ชัน AI ของรายวิชานี้ไว้'], 403);
        }
        if (UnitRepository::isExam($unit)) {
            return $this->json($response, ['ok' => true, 'skipped' => 'exam']);
        }
        if ($this->units->sectionsFor((int) $unit['id']) !== []) {
            return $this->json($response, ['ok' => true, 'skipped' => 'has_content']);
        }

        try {
            $sections = $this->draftSections((int) $user['id'], $course, $unit, 0, '', (string) ($data['ai'] ?? ''));
        } catch (AiUnavailableException $e) {
            // AI ใช้ไม่ได้ (โควตาหมด/เครื่องปิด/คีย์ผิด) — หน่วยถัดไปก็จะไม่ได้เหมือนกัน หยุดทั้งชุด
            return $this->json($response, ['ok' => false, 'stop' => true, 'error' => $e->getMessage()]);
        } catch (Throwable $e) {
            $this->logger->error('ร่างเนื้อหาทุกหน่วย: หน่วยนี้ไม่สำเร็จ: ' . $e->getMessage(), ['unit_id' => (int) $unit['id']]);

            return $this->json($response, ['ok' => false, 'error' => 'ผู้ช่วยร่างหน่วยนี้ไม่สำเร็จ']);
        }
        if ($sections === []) {
            return $this->json($response, ['ok' => false, 'error' => 'ผู้ช่วยไม่ได้ร่างเนื้อหาออกมา']);
        }

        // ระหว่างรอ AI อาจมีคนเพิ่มเนื้อหาไปแล้ว (เปิดสองแท็บ) — ไม่ซ้อนทับ
        if ($this->units->sectionsFor((int) $unit['id']) !== []) {
            return $this->json($response, ['ok' => true, 'skipped' => 'has_content']);
        }
        $sortOrder = $this->units->nextSectionSortOrder((int) $unit['id']);
        foreach ($sections as $section) {
            $this->units->createSection([
                'unit_id' => (int) $unit['id'],
                'type' => 'text',
                'title' => $section['title'],
                'content' => $section['content'],
                'sort_order' => $sortOrder++,
            ]);
        }
        // หน่วยที่เผยแพร่ไว้แต่ยังว่าง: กลับเป็นฉบับร่าง ให้ครูตรวจเนื้อหาก่อนนักเรียนเห็น
        $unpublished = ($unit['review_status'] ?? '') === 'published';
        if ($unpublished) {
            $this->units->update((int) $unit['id'], ['review_status' => 'draft']);
        }
        $this->logger->info('ร่างเนื้อหาทุกหน่วย: บันทึกแล้ว', ['unit_id' => (int) $unit['id'], 'sections' => count($sections)]);

        return $this->json($response, ['ok' => true, 'sections' => count($sections), 'unpublished' => $unpublished, 'chip' => $this->drafter->lastRoute?->chip]);
    }

    /** บันทึกหัวข้อที่ครูติ๊กเลือกจากที่ผู้ช่วยร่างไว้ ต่อท้ายเนื้อหาเดิมของหน่วย */
    public function saveDraftContent(Request $request, Response $response, array $args): Response
    {
        [$course, $unit] = $this->ownedUnit($request, $args);
        $data = (array) $request->getParsedBody();

        if (!Csrf::check($data['_token'] ?? null)) {
            Flash::error('เซสชันหมดอายุ');

            return $this->redirectToUnit($response, (int) $course['id'], (int) $unit['id']);
        }

        $draft = $_SESSION['unit_content_draft'] ?? null;
        unset($_SESSION['unit_content_draft']);

        if (!is_array($draft) || (int) $draft['unit_id'] !== (int) $unit['id']) {
            Flash::error('ไม่พบเนื้อหาที่ร่างไว้ กรุณาให้ผู้ช่วยร่างใหม่');

            return $this->redirectToUnit($response, (int) $course['id'], (int) $unit['id']);
        }

        $picked = array_map('intval', (array) ($data['pick'] ?? []));
        $sortOrder = $this->units->nextSectionSortOrder((int) $unit['id']);
        $created = 0;

        foreach ($draft['sections'] as $i => $section) {
            if (!in_array($i, $picked, true)) {
                continue;
            }

            $this->units->createSection([
                'unit_id' => (int) $unit['id'],
                'type' => 'text',
                'title' => $section['title'],
                'content' => $section['content'],
                'sort_order' => $sortOrder++,
            ]);
            $created++;
        }

        Flash::success($created > 0
            ? 'เพิ่มเนื้อหาที่ผู้ช่วยร่างไว้ ' . $created . ' หัวข้อแล้ว · แก้ไขต่อได้ตามต้องการ'
            : 'ยังไม่ได้เลือกหัวข้อที่จะบันทึก');

        return $this->redirectToUnit($response, (int) $course['id'], (int) $unit['id']);
    }

    /**
     * รายวิชาต้องเป็นของครูคนนี้ และหน่วยต้องอยู่ในรายวิชานั้น
     *
     * @return array{0:array<string,mixed>,1:array<string,mixed>}
     */
    /**
     * ให้ผู้ช่วย AI ร่างข้อมูลแผนการสอนของหน่วย (ยังไม่บันทึก — เติมลงฟอร์มให้ครูแก้แล้วกดบันทึกเอง) ตอบ JSON
     * what=outcome  → ผลลัพธ์การเรียนรู้ระดับหน่วย จากสาระสำคัญ/จุดประสงค์/สมรรถนะ (ค่าบนฟอร์มที่ยังไม่บันทึกมาก่อน)
     * what=standard → หน่วยสมรรถนะ/สมรรถนะย่อยจากมาตรฐานอาชีพของรายวิชาที่ตรงกับหน่วยนี้ + บูรณาการกลุ่มอาชีพ
     */
    public function draftPlan(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');
        [$course, $unit] = $this->ownedUnit($request, $args);
        $data = (array) $request->getParsedBody();

        if (!Csrf::check($data['_token'] ?? null)) {
            return $this->json($response, ['ok' => false, 'error' => 'เซสชันหมดอายุ กรุณารีเฟรชหน้าแล้วลองใหม่'], 419);
        }
        if ((int) ($course['ai_lesson_plan_enabled'] ?? 1) !== 1) {
            return $this->json($response, ['ok' => false, 'error' => 'ผู้ดูแลระบบปิดฟังก์ชัน AI ของรายวิชานี้ไว้'], 403);
        }

        $field = static fn (string $k, int $max = 6000): string => mb_substr(trim((string) ($data[$k] ?? '')), 0, $max);
        $unitId = (int) $unit['id'];
        $spec = [
            'course_code' => $course['code'],
            'course_name' => $course['name'],
            'unit' => $field('title', 191) ?: $unit['title'],
            'key_content' => $field('key_content'),
            'objectives' => $field('objectives'),
            'competencies' => $field('competencies'),
            'outcome' => $field('learning_outcome'),
            'topics' => implode(', ', array_filter(array_column($this->units->sectionsFor($unitId), 'title'))),
            'worksheets' => implode(', ', array_column($this->assignments->forUnit($unitId), 'title')),
        ];
        $what = (string) ($data['what'] ?? '');

        try {
            if ($what === 'standard') {
                $occupation = OccupationStandard::decode($course['occupation_standard'] ?? null);
                $career = trim((string) ($course['career_group'] ?? ''));
                if ($occupation === null && $career === '') {
                    return $this->json($response, ['ok' => false, 'error' => 'รายวิชายังไม่ได้ระบุมาตรฐานอาชีพหรือกลุ่มอาชีพ'], 422);
                }
                $objects = $this->drafter->objects((int) $user['id'],
                    'คุณเป็นผู้เชี่ยวชาญหลักสูตรอาชีวศึกษา สอศ. และมาตรฐานอาชีพ วิเคราะห์ความเชื่อมโยงของหน่วยการเรียนกับมาตรฐานอาชีพ ตอบกลับเป็น JSON อ็อบเจกต์เดียว',
                    $spec + [
                        'task' => 'unit_standard',
                        'standard' => $occupation['standard'] ?? '',
                        'occupation' => $occupation['occupation'] ?? '',
                        'rows' => array_slice($occupation['rows'] ?? [], 0, OccupationStandard::MAX_ROWS),
                        'career_group' => $career,
                        'program_type' => (string) ($course['program_type'] ?? ''),
                    ], 2);
                $found = null;
                foreach ($objects as $o) {
                    if (isset($o['uoc']) || isset($o['eoc']) || isset($o['career'])) {
                        $found = $o;
                        break;
                    }
                }
                if ($found === null) {
                    return $this->json($response, ['ok' => false, 'error' => 'ผู้ช่วยไม่ได้วิเคราะห์ออกมา กรุณาลองใหม่']);
                }
                $ref = UnitPlanFields::decode(UnitPlanFields::encode([
                    'uoc' => Drafter::text($found['uoc'] ?? ''),
                    'eoc' => $found['eoc'] ?? [],
                    'career' => Drafter::text($found['career'] ?? ''),
                ]));
                $this->auth->log('ai.unit.standard', 'unit#' . $unitId);

                return $this->json($response, ['ok' => true, 'uoc' => $ref['uoc'], 'eoc' => implode("\n", $ref['eoc']), 'career' => $ref['career'],
                    'chip' => $this->drafter->lastRoute?->chip]);
            }

            if ($spec['key_content'] === '' && $spec['objectives'] === '' && $spec['competencies'] === '' && $spec['topics'] === '') {
                return $this->json($response, ['ok' => false, 'error' => 'กรอกสาระสำคัญ จุดประสงค์ หรือสมรรถนะของหน่วยก่อน ผู้ช่วยจึงสรุปได้'], 422);
            }
            $objects = $this->drafter->objects((int) $user['id'],
                'คุณเป็นผู้เชี่ยวชาญหลักสูตรอาชีวศึกษา สอศ. เขียนผลลัพธ์การเรียนรู้ระดับหน่วยการเรียนเป็นภาษาไทย ตอบกลับเป็น NDJSON หนึ่งข้อต่อหนึ่งบรรทัด',
                $spec + ['task' => 'unit_outcomes', 'count' => 3], 6);
            $lines = [];
            foreach ($objects as $o) {
                $text = Drafter::text($o['outcome'] ?? '');
                if ($text !== '') {
                    $lines[] = $text;
                }
            }
            if ($lines === []) {
                return $this->json($response, ['ok' => false, 'error' => 'ผู้ช่วยไม่ได้สรุปออกมา กรุณาลองใหม่']);
            }
            $this->auth->log('ai.unit.outcome', 'unit#' . $unitId);

            return $this->json($response, ['ok' => true, 'text' => implode("\n", $lines), 'chip' => $this->drafter->lastRoute?->chip]);
        } catch (AiUnavailableException $e) {
            return $this->json($response, ['ok' => false, 'error' => $e->getMessage()], 503);
        } catch (Throwable $e) {
            $this->logger->error('ร่างข้อมูลแผนของหน่วยไม่สำเร็จ: ' . $e->getMessage(), ['unit_id' => $unitId, 'what' => $what]);

            return $this->json($response, ['ok' => false, 'error' => 'ผู้ช่วยร่างไม่สำเร็จ กรุณาลองใหม่อีกครั้ง'], 500);
        }
    }

    private function ownedUnit(Request $request, array $args): array
    {
        $user = $request->getAttribute('user');
        $courseId = (int) $args['courseId'];
        $course = $this->requireOwnedCourse($request, $courseId, (int) $user['id']);
        $unit = $this->units->find((int) $args['id']);

        if ($unit === null || (int) $unit['course_id'] !== $courseId) {
            throw new HttpNotFoundException($request, 'ไม่พบหน่วยการเรียนนี้');
        }

        return [$course, $unit];
    }

    /**
     * เนื้อหาที่ผู้ช่วยร่างไว้ของหน่วยนี้ (อ่านแล้วคาไว้จนกว่าครูจะบันทึกหรือปิดทิ้ง)
     *
     * @return list<array{title:string,content:string}>
     */
    private function pullDraft(int $unitId): array
    {
        $draft = $_SESSION['unit_content_draft'] ?? null;

        return is_array($draft) && (int) $draft['unit_id'] === $unitId ? $draft['sections'] : [];
    }

    /** @return array<string,mixed> */
    private function requireOwnedCourse(Request $request, int $courseId, int $teacherId): array
    {
        $course = $this->courses->find($courseId);
        if ($course === null) {
            throw new HttpNotFoundException($request, 'ไม่พบรายวิชานี้');
        }
        if (!$this->courses->canTeach($course, $teacherId)) {
            throw new HttpForbiddenException($request, 'คุณไม่ได้เป็นผู้สอนรายวิชานี้');
        }

        return $course;
    }

    private function redirectToCourse(Response $response, int $courseId): Response
    {
        return $response->withHeader('Location', Url::to("/courses/$courseId?tab=units"))->withStatus(302);
    }

    private function redirectToUnit(Response $response, int $courseId, int $unitId, string $anchor = ''): Response
    {
        return $response->withHeader('Location', Url::to("/courses/$courseId/units/$unitId/edit") . $anchor)->withStatus(302);
    }
}
