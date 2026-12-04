-- 2026-12-04: a course coupon can be limited to one course. Run once on an existing database.
-- NULL course_id = every course (as before). Deleting the course deletes its coupons too,
-- so a one-course code can never fall back to working on every course.
ALTER TABLE coupons
  ADD COLUMN course_id CHAR(36) NULL AFTER applies_to,
  ADD KEY coupons_course (course_id),
  ADD CONSTRAINT coupons_course_fk FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE CASCADE,
  ADD CONSTRAINT coupons_course_chk CHECK (course_id IS NULL OR applies_to = 'course');
