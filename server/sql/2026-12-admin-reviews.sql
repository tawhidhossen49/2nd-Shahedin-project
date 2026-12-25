-- 2026-12-25: the admin can write reviews himself, for courses and for store products.
-- Run once on an existing database.
--
-- A course review written in the admin panel belongs to no student account, so
-- user_id may now be empty. Students' own reviews are unchanged: the API still
-- makes a student's review carry their own user_id, and the unique key still
-- allows one review per student per course (empty user_ids never clash).
ALTER TABLE course_reviews MODIFY user_id CHAR(36) NULL;

-- Store products had no reviews. Only the admin writes these.
CREATE TABLE IF NOT EXISTS product_reviews (
  id            CHAR(36)     NOT NULL DEFAULT (UUID()),
  product_id    CHAR(36)     NOT NULL,
  student_name  TEXT         NOT NULL,
  rating        INT          NOT NULL,
  review_text   TEXT         NOT NULL,
  is_approved   TINYINT(1)   NOT NULL DEFAULT 1,
  created_at    DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at    DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id),
  KEY product_reviews_product (product_id),
  CONSTRAINT product_reviews_rating_chk CHECK (rating BETWEEN 1 AND 5),
  CONSTRAINT product_reviews_product_fk FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
