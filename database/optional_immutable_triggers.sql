-- OPTIONAL hardening: make the original attendance log table tamper-resistant at the DB level.
-- The application never UPDATEs or DELETEs attendance_logs; these triggers enforce that even for
-- other tools connecting with the same account.
-- Run with:  mysql -u root -p dtr_system < database/optional_immutable_triggers.sql

DELIMITER $$

DROP TRIGGER IF EXISTS attendance_logs_no_update $$
CREATE TRIGGER attendance_logs_no_update BEFORE UPDATE ON attendance_logs
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'attendance_logs is append-only';
END $$

DROP TRIGGER IF EXISTS attendance_logs_no_delete $$
CREATE TRIGGER attendance_logs_no_delete BEFORE DELETE ON attendance_logs
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'attendance_logs is append-only';
END $$

DELIMITER ;
