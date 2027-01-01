-- 0046 - account fields holding the create form's placeholders become empty (NULL).
--
-- Until 2026-10-01 the Create User form filled every field it did not collect with the placeholder
-- 'N/A' (field switched off in the registration settings) or 'TBD' (switched on, left blank). Two
-- consequences, both measured before this was written:
--   * users.email is UNIQUE, so the second account created without an address failed on a duplicate
--     'N/A' (HTTP 409) - a fresh install ships no registration settings, so an admin could create
--     exactly one account from the form;
--   * the edit panel shows email in an <input type="email">, and the browser refuses to submit 'N/A' -
--     the profile of every such account could not be saved until someone cleared the field by hand.
-- The form now stores NULL for a field left out. This clears the placeholders already stored. Only the
-- exact placeholder strings are touched; re-runnable.
UPDATE users SET email      = NULL WHERE email      IN ('N/A', 'TBD');
UPDATE users SET full_name  = NULL WHERE full_name  IN ('N/A', 'TBD');
UPDATE users SET phone      = NULL WHERE phone      IN ('N/A', 'TBD');
UPDATE users SET department = NULL WHERE department IN ('N/A', 'TBD');
UPDATE users SET notes      = NULL WHERE notes      IN ('N/A', 'TBD');
