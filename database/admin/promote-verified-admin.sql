-- Owner-run only, after approving the exact dedicated account in phpMyAdmin.
-- Run the preflight SELECT by itself first. Replace 0 with the new account's verified numeric ID.
-- SELECT id, email, role, account_status FROM users WHERE id = 0;
-- SELECT DATABASE() AS selected_database;
--
-- Prepare the four variables below in a private local copy, outside the website.
-- Confirm the database name and exact stored email against the preflight result.
-- Set the approval variable to 'PROMOTE VERIFIED ACCOUNT' only after confirming the row.
-- Leave the rest of the statement unchanged. Run the complete batch in one SQL tab.
SET @verified_database := NULL;
SET @verified_user_id := NULL;
SET @verified_email := NULL;
SET @owner_approval := NULL;

START TRANSACTION;

UPDATE users
SET role = 'administrator'
WHERE id = @verified_user_id
  AND BINARY email = BINARY @verified_email
  AND BINARY DATABASE() = BINARY @verified_database
  AND BINARY @owner_approval = BINARY 'PROMOTE VERIFIED ACCOUNT'
  AND role = 'student'
  AND account_status = 'active'
  AND NOT EXISTS (SELECT 1 FROM items WHERE reporter_id = users.id)
  AND NOT EXISTS (SELECT 1 FROM claims WHERE claimant_id = users.id);

SET @promoted_count := ROW_COUNT();
COMMIT;

SELECT @promoted_count AS promoted_accounts;
SELECT id, role, account_status
FROM users
WHERE id = @verified_user_id
  AND BINARY email = BINARY @verified_email
  AND BINARY DATABASE() = BINARY @verified_database
  AND BINARY @owner_approval = BINARY 'PROMOTE VERIFIED ACCOUNT';

SET @verified_database := NULL, @verified_user_id := NULL, @verified_email := NULL, @owner_approval := NULL, @promoted_count := NULL;
