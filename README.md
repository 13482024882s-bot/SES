# Student Enrollment System

SES is a Laravel application for student records, academic setup, enrollment, payment recording, and operational reports. It uses Blade views and has no login or registration screen: an account switcher in the sidebar chooses which SES account the browser session uses.

## Requirements

- PHP 8.3 or later with PDO MySQL (MariaDB/MySQL) or PDO SQLite (local development)
- Composer and Node.js/npm
- MariaDB 10.11 or MySQL 8, or SQLite for local development
- MariaDB/MySQL for the automated tests

## Setup

1. Copy `.env.example` to `.env`, set the database connection/name/user/password, and generate an application key with `php artisan key:generate`.
2. Install dependencies with `composer install` and `npm install`.
3. Run `php artisan migrate` to create the relational schema, reporting views, and query indexes. MySQL/MariaDB also receive the stored functions, transactional procedures, and integrity triggers; SQLite skips those engine-specific routines.
4. Run `php artisan db:seed` to add the default accounts (`admin` - Admin, `staff` - Staff, `viewer` - User) and demonstration academic records.
5. If every administrator account is lost, recreate one from the command line:

   ```powershell
   php artisan ses:make-admin admin@example.com
   ```

   The command requires confirmation and refuses to run while an active administrator exists.
6. Build front-end assets using `npm run build`, then start the application with `php artisan serve`.

The standalone `student_enrollment_system.sql` script is for a new, empty MySQL/MariaDB database and includes the schema, constraints, indexes, routines, triggers, roles, sample records, and reporting views. Run it with a database administrator account because it creates a database and roles; never put that account's credentials in the script. For application setup, use the Laravel migrations.

## Access and workflows

- There is no login or registration. The first visit uses the first active **User** account (then Staff, then Admin); the account switcher at the top of the sidebar changes the account for the session.
- **User** accounts can only view school data: dashboard, students, academic setup, enrollments, payments, and reports (including CSV export). Write pages return HTTP 403.
- **Staff** accounts can also create, edit, and delete students and academic setup records, enroll and drop students, and record payments.
- **Admin** accounts can do everything Staff can, and also manage accounts in **User accounts** (add Admin/Staff/User accounts, change role/status, delete). The system keeps at least one active administrator, and an admin cannot delete the account they are currently using.
- The switcher is intended for classroom demonstration: anyone who can open the site can choose an Admin account.
- Enrollment and drop operations, section-capacity changes, and payment recording run in Laravel database transactions. Enrollment/capacity changes lock the affected section row on MySQL/MariaDB, and failures roll back without partially changing records. The standalone SQL procedures also commit successful transactions and roll back when validation or integrity checks fail.
- MySQL/MariaDB triggers enforce enrollment capacity, active-student/payment eligibility, section-capacity integrity, and append-only payments for direct SQL writes. They are not installed on SQLite.
- The Laravel application uses its Eloquent services rather than calling the stored procedures. The procedures are standalone SQL entry points for database demonstrations and manage their own transactions; do not call them inside an already-open transaction.
- Reports read the six reporting views: student, enrollment, section-availability, payment, and student term summary datasets with term/status filters, plus a user-account report for Admin accounts only. CSV exports are spreadsheet-compatible; use the browser's **Print / Save PDF** action for PDF output.

## Database administration

The SQL script creates three database roles without creating users or storing passwords: `ses_readonly_role` (SELECT), `ses_app_role` (school-record DML and routine execution), and `ses_migration_role` (schema changes for deployments). A DBA must create named MySQL/MariaDB users, grant the appropriate role, and configure it as each user's default role. The app roles in SES are application-level permissions and are separate from these database roles. Use distinct database accounts for normal application traffic and migrations.

For an InnoDB backup, use a DBA-provisioned account with the required backup privileges and keep the output in a protected location:

```sh
mysqldump --single-transaction --routines --triggers student_enrollment_system_copy_db > ses-backup.sql
```

To verify a restore without replacing the working database, restore into a new empty database and check the schema and sample data:

```sh
mysql -e "CREATE DATABASE ses_restore_verify CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
mysql ses_restore_verify < ses-backup.sql
```

Database roles and user grants are managed separately from the table dump. Reapply them through the DBA process after recovery.

## Validation

The test suite runs on MariaDB/MySQL in a separate database named `student_enrollment_system_testing`, using the host, port, username, and password from `.env`. Create it once; the tests erase its contents on every run:

```sql
CREATE DATABASE student_enrollment_system_testing CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```


```powershell
php artisan test
vendor\bin\pint --test
```

Feature tests cover enrollment and payment validation plus the database functions, procedures, triggers, and CHECK constraints. The Laravel migrations remain the supported application schema path. For an existing installation, use `php artisan migrate`; do not run `migrate:fresh` unless you intend to delete existing data.

The SES workflow tests pass. Four inherited starter-kit tests currently error because they request login/profile routes intentionally disabled by this project; these tests need to be reconciled before treating the full suite as green.
