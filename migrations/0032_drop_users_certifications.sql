-- 0032 - Drop users.certifications.
--
-- A free-text 'Certifications / Skills' field on the user record: the last remnant of the
-- skills feature removed in 0031 (out of scope; to be reworked before launch). Empty for
-- every user when dropped.

ALTER TABLE users DROP COLUMN certifications;
