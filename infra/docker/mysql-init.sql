-- Separate database for the PHPUnit suite (phpunit.xml uses rafgo_test).
CREATE DATABASE IF NOT EXISTS rafgo_test CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
GRANT ALL PRIVILEGES ON rafgo_test.* TO 'rafgo'@'%';
