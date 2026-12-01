# Module Documentation: MariaDB Databases & phpMyAdmin SSO

## 1. Overview
The Databases module provides isolated MariaDB / MySQL management for hosting accounts on HPanel:
- Database creation and deletion strictly prefixed with `<username>_` (e.g. `alicecorp_wp`).
- Dedicated database user creation, password management, and host allow-listing (`localhost`, `%`, or specific remote IPs).
- Fine-grained database privilege assignment (`ALL PRIVILEGES`, `SELECT`, `INSERT`, `UPDATE`, `DELETE`, `CREATE`, `DROP`, `INDEX`, `ALTER`, etc.).
- Resource limit enforcement based on hosting package (`max_databases` and `max_db_users`).
- On-demand database export (SQL dump via `mysqldump` to `/home/<username>/backups/`) and usage synchronization.
- One-click SSO to bundled phpMyAdmin / Adminer using short-lived, single-use signed tokens served on an isolated domain.

---

## 2. Security Architecture & Threat Mitigations

### 2.1 Strict Account Isolation & Prefixing
Every database and database user created by an account must adhere to strict prefix constraints:
- **Database Name**: Must start with `<username>_`, followed by lowercase alphanumeric characters and underscores (`^[a-z0-9_]{1,40}$`). Total length is capped at 64 characters (MariaDB maximum identifier length).
- **Database Username**: Must start with `<username>_`, followed by lowercase alphanumeric characters and underscores (`^[a-z0-9_]{1,16}$`). Total length is capped at 32 characters (MariaDB maximum user length).
- Customers cannot manipulate, view, grant privileges to, or drop databases belonging to other Linux accounts.

### 2.2 Privilege Whitelist & Argument Array Execution
- Privileges are checked against an immutable allow-list of database-level grants. Administrative grants (`SUPER`, `FILE`, `GRANT OPTION`, `SHUTDOWN`) are strictly rejected.
- External commands in the Go Agent run strictly with argument arrays (e.g., `exec.CommandContext(ctx, "mysql", "--defaults-file=/etc/mysql/debian.cnf")`).
- **Zero Cleartext Exposure in Process Tables**: SQL commands containing user credentials or passwords are fed into the MariaDB client via `cmd.Stdin` pipes. Passwords never appear as command-line arguments in `ps aux` or process tables.

### 2.3 Single-Use Signed phpMyAdmin SSO (Per-Node)
- Database users and hosting accounts can initiate one-click single-sign-on sessions into their assigned server node's isolated phpMyAdmin instance.
- **Per-Node URL Configuration (`servers.pma_url`)**: Each server node stores an optional unique `pma_url` (HTTPS host-only, e.g. `https://pma.nexorafox.in` for Node 1, no path). If a node has no `pma_url` configured, "Open phpMyAdmin" refuses to guess a URL from the hostname and shows `"phpMyAdmin is not set up on <node name>"`. Administrators can test `<pma_url>/signon.php` directly from Server Nodes (`Test phpMyAdmin`), expecting HTTP 403 when called without a token.
- **Token Generation**: The panel issues a cryptographically random, 64-character hexadecimal token (32 random bytes) expiring in 60 seconds (`expires_at`), stored hashed with SHA-256 in `pma_sso_tokens` and bound to `account_id`, `server_id`, `user_id`, and optional `target_db`.
- **Browser Redirect**: Browser redirects to `<pma_url>/signon.php?token=<raw_token>`. Requests to `signon.php` without a valid token always return HTTP 403.
- **Cross-Node Authenticated Redemption**: `signon.php` reads `/etc/hpanel-pma.ini` (`root:www-data 0640` outside `/var/www/pma`) and sends `POST /internal/pma/redeem` with JSON `{token, node_id}` plus `X-PMA-Timestamp` and `X-PMA-Signature = HMAC-SHA256(PANEL_PMA_SHARED_SECRET, "<timestamp>.<token>.<node_id>")` (verified with `hash_equals`, 60-second skew window, rate-limited at 30/min per IP). The panel requires `node_id` to match the token's `server_id`, atomically consumes the token (`used_at`), calls `db.sso_create` strictly on that node, and returns HTTP 403 with zero detail on every failure.
- **Temporary MariaDB User**: The agent first verifies the Linux account exists on that node, then provisions a temporary MariaDB user `pma_<random>` on `'localhost'` with `MAX_USER_CONNECTIONS 2` and `GRANT ALL` strictly on `` `<account>\_%`.* `` (no global privileges or `SHOW DATABASES`).
- **Session Tracking & Pruning**: The session is recorded in `pma_sso_sessions`. A scheduled job (`PrunePmaSsoSessionsJob` via `pma:prune-sessions`) runs every 10 minutes to drop temporary users older than 30 minutes across every node via `db.sso_revoke`.
- **Installation**: Use `deploy/install-pma.sh` (or `deploy/install-node.sh --with-pma`) with `PMA_DOMAIN`, `PANEL_URL`, and `NODE_ID` to install checksum-verified phpMyAdmin (`auth_type=signon`, `SignonSession=hpanel_pma`, `host=127.0.0.1`, `AllowRoot=false`, `AllowArbitraryServer=false`), prompt hidden for `/etc/hpanel-pma.ini`, configure Nginx + Let's Encrypt TLS, and verify `signon.php` returns HTTP 403 without a token.

### 2.4 SQL Import & Security Hardening
- **Stream Processing**: The agent streams SQL dumps (`.sql` and `.sql.gz`) over `stdin` directly into `mysql`.
- **Restricted Execution**: The import executes under an isolated, temporary MariaDB user with access strictly limited to the target database (never executed as root).
- **Statement Rejection**: The Go agent scans the SQL stream and rejects dumps containing `CREATE USER`, `GRANT`, `DROP DATABASE` targeting unauthorized databases, or `USE` targeting databases other than the target.
- **Resource Constraints**: Dumps are enforced to a 500 MB limit with a 15-minute timeout. Error outputs are truncated to 500 characters.
- **Path Confinement**: Dumps must reside strictly inside the customer home directory (`/home/<username>/`). Symlinks pointing outside the home directory are rejected.

### 2.5 Backup Path Confinement
- Database dumps initiated via `db.dump` must strictly write inside `/home/<username>/backups/`.
- File paths are normalized with `filepath.Clean` and verified to reside inside the account's backup directory.

---

## 3. Go Agent Typed Actions

| Action | Input Schema | Purpose |
|---|---|---|
| `db.create` | `username`, `db_name`, `charset`, `collate` | Provisions database with UTF-8 character set (`utf8mb4_unicode_ci`). |
| `db.drop` | `username`, `db_name` | Drops database idempotently (`DROP DATABASE IF EXISTS`). |
| `dbuser.create` | `username`, `db_user`, `password`, `remote_host`, `max_user_connections` | Creates database user with connection caps from package. |
| `dbuser.set_password` | `username`, `db_user`, `password`, `remote_host` | Rotates database user password safely via stdin. |
| `dbuser.grant` | `username`, `db_user`, `db_name`, `privileges[]`, `remote_host` | Grants allowed privileges on `<db_name>.*` to user. |
| `dbuser.revoke` | `username`, `db_user`, `db_name`, `remote_host` | Revokes all privileges on `<db_name>.*` from user. |
| `dbuser.drop` | `username`, `db_user`, `remote_host` | Deletes database user idempotently. |
| `db.dump` | `username`, `db_name`, `output_file` | Exports database to `/home/<username>/backups/` using `mysqldump`. |
| `db.import` | `username`, `db_name`, `input_file` | Streams SQL or gzipped dump under restricted user, enforcing 500 MB limit, timeouts, and statement allowlists. |
| `db.list_usage` | `username` | Queries `information_schema.tables` to calculate storage in bytes per database. |
| `db.sso_create` | `account_username`, `database` | Provisions temporary MariaDB user with `MAX_USER_CONNECTIONS 2` and grant strictly on `<account>\_%`.*. |
| `db.sso_revoke` | `db_user` | Drops temporary MariaDB SSO user. |

---

## 4. Failure Recovery & Troubleshooting

### 4.1 MariaDB Connection or Socket Errors
If the agent reports `mariadb query error: connect failed`:
1. Check MariaDB service status: `systemctl status mariadb`.
2. Verify Debian maintenance credentials: `/etc/mysql/debian.cnf` must be readable by root.
3. Verify unix socket availability: `ls -la /run/mysqld/mysqld.sock`.

### 4.2 Database Privileges Out of Sync
If privileges were manually altered or corrupted:
1. Re-run privilege assignment from the panel UI: "Manage Privileges" &rarr; select privileges &rarr; "Apply Privileges".
2. The agent executes `GRANT ... FLUSH PRIVILEGES;` idempotently.

### 4.3 Restoring from an SQL Dump
1. Dumps created by the panel reside in `/home/<username>/backups/<dbname>_<timestamp>.sql`.
2. Restores can be triggered via the agent's `db.import` action or command line:
   ```bash
   mysql --defaults-file=/etc/mysql/debian.cnf <dbname> < /home/<username>/backups/<dumpfile>.sql
   ```

