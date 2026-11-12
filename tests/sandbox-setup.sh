#!/bin/bash
# Recreates the TEST environment on a fresh Debian/Ubuntu sandbox (needs root + apt). Development aid only: not part of the deployment.
# Installs PHP CLI + MariaDB, starts MariaDB, creates two empty test databases and a throwaway user with a RANDOM password,
# then prints the environment variables that tests/run.php needs.
set -e
export DEBIAN_FRONTEND=noninteractive
apt-get update -qq
apt-get install -y -qq php-cli php-mysql php-mbstring mariadb-server >/dev/null
mkdir -p /run/mysqld && chown mysql:mysql /run/mysqld
if ! mariadb-admin ping --silent 2>/dev/null; then
  rm -f /run/mysqld/mysqld.sock /run/mysqld/mysqld.pid
  setsid nohup mysqld_safe --user=mysql >/tmp/mysqld_safe.log 2>&1 </dev/null &
  for i in $(seq 1 40); do mariadb-admin ping --silent 2>/dev/null && break; sleep 0.5; done
fi
PW="$(head -c 18 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 20)"
mariadb -e "CREATE DATABASE IF NOT EXISTS aryahub_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
 CREATE DATABASE IF NOT EXISTS aryahub_dump_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
 CREATE USER IF NOT EXISTS 'arya_ci'@'127.0.0.1' IDENTIFIED BY '$PW'; ALTER USER 'arya_ci'@'127.0.0.1' IDENTIFIED BY '$PW';
 GRANT ALL ON aryahub_test.* TO 'arya_ci'@'127.0.0.1'; GRANT ALL ON aryahub_dump_test.* TO 'arya_ci'@'127.0.0.1'; FLUSH PRIVILEGES;"
echo "export TEST_DB_HOST=127.0.0.1 TEST_DB_NAME=aryahub_test TEST_SCRATCH_DB=aryahub_dump_test TEST_DB_USER=arya_ci TEST_DB_PASS=$PW"
echo "# then:  php tests/run.php"
