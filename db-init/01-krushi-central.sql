-- Created automatically by the MariaDB entrypoint on FIRST initialization only.
-- The compose environment only declares MARIADB_DATABASE=krushi_kendra; the
-- central app needs its own database and the same application user.
CREATE DATABASE IF NOT EXISTS krushi_central CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
GRANT ALL PRIVILEGES ON krushi_central.* TO 'kk_user'@'%';
FLUSH PRIVILEGES;
