-- Optional production hardening template (DO NOT run with default password).
-- Replace 'STRONG_RANDOM_PASSWORD_HERE' and configure Apache/env vars:
--   DB_HOST=localhost
--   DB_USER=speedtech_app
--   DB_PASS=STRONG_RANDOM_PASSWORD_HERE
--   DB_NAME=demo

CREATE USER IF NOT EXISTS 'speedtech_app'@'localhost'
    IDENTIFIED BY 'STRONG_RANDOM_PASSWORD_HERE';

REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'speedtech_app'@'localhost';

GRANT SELECT, INSERT, UPDATE, DELETE
    ON `demo`.*
    TO 'speedtech_app'@'localhost';

FLUSH PRIVILEGES;
