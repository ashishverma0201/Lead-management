# Lead-management

Speed Technolabs is a PHP & MySQL website and lead-management CRM featuring a project cost calculator, role-based admin/employee dashboards, follow-up reminders, notes timeline, live team chat, analytics, audit logs, email-verified signup with admin approval, forgot password, email alerts, and CSRF, SQLi, XSS, and rate-limiting security.

## Key Features
- **Public Website & Lead Capture:** Service/product pages, interactive project cost & timeline calculator (with estimate handoff to the inquiry form), contact page, and rate-limited inquiry form (`query.html` / `query.php`).
- **Authentication & Access Control:**
  - Temporary employee registration (`pending_signups`) with 24-hour email verification and **admin approval workflow** (`admin_approvals.php`) before accounts enter `signup` and gain login access.
  - Forgot/reset password flow with SHA-256 hashed single-use tokens.
  - Role-based Admin & Employee dashboards with 15-minute idle session timeout.
- **Customer Portal:** Customer signup collects a phone number and Individual/Company account details, editable from profile settings; verified customer sign-in and inquiry history; each customer can have up to 3 active inquiries. Each Completed/Converted or Lost lead frees one slot for a new inquiry. Registered customer emails require an authenticated, verified session on the public inquiry endpoint.
- **Lead Management:** Assignment/reassignment, lead temperature (`Hot`/`Warm`/`Cold`), status pipeline, live notifications, follow-up reminders (`Overdue` / `Due Today` / `Upcoming`), and notes/activity timeline (`lead_details.php`).
- **Team Chat:** Direct 1-on-1 messaging (`chat.php` + `chat_api.php`) between verified admins and employees with unread badges, live polling, and read receipts.
- **Admin Tools:** Analytics & leaderboard (`admin_analytics.php`), Team Management (`admin_team.php`), Pending Approvals (`admin_approvals.php`), paginated Audit Log (`admin_audit_log.php`), and automatic capacity-aware assignment of unassigned Website/Ads leads (`admin_automation.php`) with an admin on/off control and FIFO waiting queue.
- **Email Alerts:** Automated PHPMailer alerts for new leads, employee assignments, pending approvals, approval/rejection updates, and password resets.
- **Security Hardening:** Prepared statements across all SQL queries, CSRF tokens + same-origin verification (`csrf.php`, POST-only logout), output escaping, DB-backed rate limiting (`login_attempts`, `rate_limits`), hardened session cookies, `MYSQLI_OPT_LOCAL_INFILE` disabled, HTTP security headers, and `.htaccess` restrictions blocking direct access to internal helpers, `.sql`, and `vendor/`.

## Tech Stack
- PHP 8.2 (`mysqli`, `mbstring`)
- MySQL / MariaDB (XAMPP)
- HTML5, CSS3, Vanilla JavaScript
- [PHPMailer](https://github.com/PHPMailer/PHPMailer) via Composer

## Setup
1. Place the project in your web root (e.g. `C:\xampp\htdocs`) and install dependencies:
   ```bash
   composer install
   ```
2. Create the `demo` database and run the SQL migration files in order (after creating base `signup` and `leads` tables):
   - `admin_features_migration.sql`
   - `lead_assignment_events_migration.sql`
   - `lead_automation_migration.sql`
   - `password_resets_migration.sql`
   - `login_attempts_migration.sql`
   - `rate_limits_migration.sql`
   - `chat_messages_migration.sql`
   - `lead_followups_migration.sql`
   - `audit_logs_migration.sql`
   - `pending_signups_migration.sql`
   - `customer_signup.sql`
   - For an existing `customers` table, run `customer_phone_migration.sql` once to add the phone column. Skip it if the table was newly created from the updated `customer_signup.sql`.
   - For an existing `customers` table, run `customer_company_migration.sql` once to add account type and company name. Skip it if the table was newly created from the updated `customer_signup.sql`.
   - `customer_inquiries_migration.sql`
   - `customer_lead_contact_migration.sql` (backfills phone/company on existing customer-linked CRM leads)
   - `customer_agent_migration.sql`
   - For an existing `customers` table created before profile photos were added, run `customer_profile_image_migration.sql` once. Skip this migration if the table was just created from the updated `customer_signup.sql`.
   - The PHP/web-server account needs write permission to the `customer-profile-uploads` directory created beside the web root; uploaded pictures are stored outside the public web directory and served only to the signed-in customer.
3. Configure SMTP environment variables in Apache/system env for emails:
   - `APP_BASE_URL` (trusted public app URL, e.g. `https://crm.example.com`; defaults to `http://localhost` for local XAMPP)
   - `SMTP_HOST` (default `smtp.gmail.com`)
   - `SMTP_PORT` (default `587`)
   - `SMTP_USERNAME`
   - `SMTP_PASSWORD`
   - `SMTP_FROM`
   - `SMTP_FROM_NAME`
4. *(Optional production hardening)* Override DB settings via `DB_HOST`, `DB_USER`, `DB_PASS`, `DB_NAME` and see `security_db_user.sql` for a least-privilege MySQL user template.
