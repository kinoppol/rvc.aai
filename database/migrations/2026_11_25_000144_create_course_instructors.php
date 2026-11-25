<?php

declare(strict_types=1);

use App\Migration\Migration;
use App\Migration\Runner;

/**
 * ครูร่วมสอน: เจ้าของรายวิชาเชิญครูคนอื่นมาช่วยสอน ดูและเพิ่ม/แก้ไขเนื้อหาของรายวิชาได้
 * (หน่วยการเรียน แบบทดสอบ ใบงาน ตรวจงาน) ส่วนข้อมูลรายวิชา ผู้เรียน และรายชื่อครูร่วมสอนยังเป็นของเจ้าของ
 */
final class CreateCourseInstructors extends Migration
{
    public function description(): string
    {
        return 'รายวิชา: เชิญครูร่วมสอน (course_instructors)';
    }

    public function up(Runner $db): void
    {
        $db->exec(sprintf('CREATE TABLE IF NOT EXISTS `%s` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `course_id` INT UNSIGNED NOT NULL,
            `user_id` INT UNSIGNED NOT NULL,
            `added_by` INT UNSIGNED NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uk_course_instructor` (`course_id`, `user_id`),
            KEY `ix_course_instructor_user` (`user_id`),
            CONSTRAINT `fk_course_instructor_course` FOREIGN KEY (`course_id`) REFERENCES `%s` (`id`) ON DELETE CASCADE,
            CONSTRAINT `fk_course_instructor_user` FOREIGN KEY (`user_id`) REFERENCES `%s` (`id`) ON DELETE CASCADE
        ) %s', $this->table('course_instructors'), $this->table('courses'), $this->table('users'), $this->options()));
    }

    public function down(Runner $db): void
    {
        $db->exec(sprintf('DROP TABLE IF EXISTS `%s`', $this->table('course_instructors')));
    }
}
