# iOPD Triage v2 — COMPLETE LAPTOP TRANSFER GUIDE

Last updated: 2026-12-03

This guide prepares a clean Windows/XAMPP installation on another computer. Transfer the application code only, then use `install.php` on the new computer to create an empty database and new staff accounts. This does not move patient history, audit history, or existing staff accounts. Do not transfer a database dump, patient records, account hashes, or local database credentials.

## Hospital LAN deployment: status and prerequisites

For browser access on the server computer, always use `http://127.0.0.1/iopd_triage2/` or `http://127.0.0.1/iopd_triage2/login.php`. `127.0.0.1` addresses only the local server and cannot be used by staff laptops. After Apache, MySQL, HTTPS, and firewall requirements are approved, staff should use the new server computer's assigned LAN address or hospital DNS name instead.

This transfer guide is not a hospital go-live approval. The current XAMPP computer has not been approved for LAN access. Do not change Apache's network binding or Windows Firewall rules until hospital IT approves the host and the required client subnet.

The server address must be assigned or reserved by hospital IT (static address or DHCP reservation) and, preferably, mapped to a hospital-only DNS name. Do not rely on an address shown by `ipconfig`; it may change or belong to a non-hospital network.

Before staff access is enabled, hospital IT must approve and configure HTTPS, LAN-only firewall rules, server access controls, and encrypted backups with a tested restore process. Keep XAMPP, phpMyAdmin, setup scripts, and database dumps inaccessible to other network clients. Do not expose this system to the public internet.

### Database configuration for a hosted environment

- Do not use MySQL `root` or a blank database password for a hospital deployment. Use a dedicated database account, a unique secret, and restrict that account to the application database. The application currently performs schema checks/updates at runtime, so its required database permissions must be reviewed before narrowing privileges.
- `includes\config.php` supports server environment variables `IOPD_DB_HOST`, `IOPD_DB_USER`, `IOPD_DB_PASS`, and `IOPD_DB_NAME`; environment values take precedence over local settings. Store these in server-side configuration with access limited to administrators, not in source files or chat.
- Set `IOPD_ENV=production` in the web-server environment. In this mode, the application refuses a `root` database user or an empty database password.
- A fresh install stores the submitted database settings in `includes\db_config.local.php`. The `includes\.htaccess` rule blocks direct HTTP access to that directory, but filesystem permissions must also prevent unauthorized users from reading the file. If server environment variables are used, they override this local file.
- The default `root` / blank-password values are for local XAMPP development only. Do not enable LAN access with those defaults.
- After setup, remove `install.php`, `migrate_schema_v2.php`, and `migrate_er_tables.php`.

## Recent updates included in this copy

- Shared, responsive sizing and spacing for application cards, forms, buttons, tables, and dashboard summary cards.
- Inter is self-hosted in `css\fonts\` for consistent typography without relying on an internet connection; its SIL Open Font License is included at `css\fonts-OFL.txt`. The prescription print page also uses the local Inter font.
- New Triage vital-sign cards use a consistent grid and card height. DSS uses existing measured data, presents a nurse-review state when findings are insufficient, and supports documented final-category overrides.
- Vital input minimums and maximums are enforced in the form and server-side validation: systolic BP 40–300, diastolic BP 20–200, heart rate 20–250, temperature 25–45 °C, SpO₂ 0–100%, respiratory rate 1–100, weight 0.1–500 kg, and height 20–250 cm. Weight and height are not required.
- Patient Registry has a clear search layout, aligned profile form, an Edit-only action, and helpful empty/no-match guidance with an Add Patient action. Weight and height examples in New Triage are example values, not the word “Optional.”
- Wide patient tables scroll horizontally on smaller screens; All Records printing retains a full-width table.
- New Triage has a compact GCS assessment with scored standard Eye, Verbal, and Motor choices and a live total. GCS is optional; if any component cannot be assessed, leave GCS unscored and document the limitation in clinical notes. GCS below 9 recommends Category 1; GCS 9–12 recommends Category 2. MEWS, SpO₂, and pain triggers remain active; with no Emergency/Urgent trigger, MEWS 0–2 defaults to Non-Urgent, while elevated MEWS without a specific trigger remains for nurse review. Configured RR scores are ≤8: 3, 9–11: 1, 12–20: 0, 21–24: 2, and ≥25: 3; temperature 36.5–37.5 °C scores 0 and 38.1–39.0 °C scores 1. ABCD findings are not inferred from vitals. GCS and DSS results are saved and shown in clinical and doctor views.
- Final triage results are presented as Emergency, Urgent, or Non-Urgent. Emergency encounters bypass the routine queue and receive no routine queue number; active, signed-in staff pages check for emergency alerts every 10 seconds and provide a link to the patient record.
- Doctor Queue contains Urgent and Non-Urgent consultations only. Emergency arrivals use the separate Emergency Queue and do not receive routine queue numbers.
- From an active non-emergency consultation, a Doctor can use Transfer / Refer Patient to send a patient to ER. The transfer changes the encounter to Emergency, closes its regular queue entry, creates or reopens a Pending Emergency Queue entry, and records the referral reason and queue event. ER referrals cannot be assigned to an individual doctor; ER staff manage the case from the Emergency Queue.
- Patient Queue is separate from Patient Log. Emergency and Urgent / Non-Urgent are selectable queues with different tables. Emergency shows patient name, classification, MEWS score, time assessed, and details; it has no regular queue number. The regular table shows queue number, patient name, classification, waiting time, status, and details. Urgent tickets are called before Non-Urgent tickets, FIFO within each group. Patient Log remains a searchable record history without queue controls or ticket numbers.
- Returning Patient Lookup shows up to five recent profiles initially; searching by name or hospital MRN searches matching registry entries.
- The Temporary emergency case option generates a temporary case ID, allows optional GCS and other unrecorded clinical fields, and saves directly for ER referral without an analysis step or routine queue number.
- Triage submissions use a unique request token and a database uniqueness constraint to prevent a retried submission from creating a second encounter. Existing databases add the token field and index through the application schema migration.
- Fresh installs create the notifications table and unread/created-time indexes. The first-install database contains schema and starter accounts only; it does not migrate patient or historical records.
- Audit Log supports search, user/action/date filters, and pagination with a fixed 20-row page size. Manage Users rechecks the signed-in administrator password for account creation/status/password changes and requires matching new-password fields.
- The configured `ADMIN_GMAIL` account is the Super Admin. Existing installations promote that account on first database access; other Admin accounts remain monitoring-only and cannot open Manage Users or the password reset page. Sign in again after the role migration if an existing session is invalidated.
- The existing Nicole account (`nicole@gmail.com`) is promoted from Admin to an internal `chief` role on first database access. Its sidebar label is **Admin**, and the account can view the Admin Dashboard, reports, aggregate CSV, and submitted cases in read-only mode.
- Doctor diagnosis, assessment notes, test/procedure recommendations, and prescription are separate fields. A Doctor must approve a non-empty prescription before completing that consultation; a later prescription edit clears approval. Nurses can print only approved prescriptions, which show the approving Doctor and timestamp.
- The approved-prescription print page uses the local Inter font, a clearer responsive on-screen layout, and A4 portrait print styling.
- Doctor queues, patient lists, record links, alerts, and update APIs enforce the Doctor's assigned department. Cross-department patient access is denied.
- Reports support annual and custom date ranges, monthly volume, classification, peak-hour, and department counts. `seed_synthetic_2025.php` is an opt-in CLI tool for a database ending in `_demo` or `_test`; do not run it against live data.
- Removed the "Live database reports" text from the Analytics / Reports page header.
- The Admin Dashboard includes a daily report with department activity, common complaints, and a link to that day’s records. All Records, Patient Log, Patient Registry, and My Patients support bounded pagination and search/filter controls.
- Super Admin has a separate Manage Departments page. Adding a department requires password confirmation in a popup; custom departments appear in account/referral selectors. Edit opens department-name and status controls, and the directory supports search, status filtering, and 10 rows per page.
- All Records uses compact table rows and omits the BP and HR columns from its listing; full clinical details remain available in the record view.

## Transfer contents

Copy the application folder at `C:\xampp\htdocs\iopd_triage2\`, including `api`, `assets`, `css`, `data`, `includes`, and `js`, plus the PHP application pages. The `assets\medcon-logo.jpg` image is required by the shared layout, and `data\philippines_address.json` is required by the address form. This project has no dependency-install step; it uses PHP `mysqli` and the XAMPP MySQL/MariaDB service.

Do not copy any SQL database dump or `includes\db_config.local.php` to the new computer. Older project copies may contain `database.sql`, which can include account hashes, patient/clinical data, and destructive table-recreation statements. The current source intentionally omits that dump; `install.php` creates the empty schema and new staff accounts. No patient or clinical records should be transferred for this clean setup. The `.htaccess` denial of SQL files is only a secondary safeguard, not a reason to include a dump.

If an older source folder still contains `database.sql`, exclude it from the copy. Do not copy `C:\xampp\mysql\data`.

The latest application code includes the separate Patient Queue/Patient Log views, independent daily U/N queue numbers, Urgent-first FIFO calling, returning-patient lookup limits, registry, GCS, DSS, emergency workflows, referrals, and notifications. The installer's fresh schema includes the current queue, DSS, GCS, temporary-case, submission-token, registry, notification, Doctor prescription-approval, triage-referral, Emergency Queue, and Emergency Queue event-history tables. Nurses no longer select tests or override departments; Doctors enter recommended tests and procedures.

Existing databases recalculate stored MEWS component, total, and priority scores once using the current formula when the versioned `mews-user-vital-ranges-v6-restore` migration is applied. Back up an existing database before deploying an application update; validate the migration on a separate test copy first. The current local database was checked on 2026-12-03: the referral/emergency tables and required fields are present, and this migration is already recorded. Existing local patient records remain local and are not part of this clean transfer.

## Application folder layout

```
c:\xampp\htdocs\iopd_triage2\
├── COMPLETE_TRANSFER_GUIDE.md    ← THIS FILE — READ FIRST
├── USER_MANUAL.md                ← Role-based instructions
├── .htaccess                     ← Disables directory listing and denies SQL access
├── install.php                   ← Fresh setup; remove after setup
├── assets\                        ← Required hospital logo
├── data\                          ← Required address lookup data
├── includes\                      ← Configuration and shared application code
├── api\                           ← Triage analysis, save, export, and queue APIs
├── css\ and js\                   ← Application styles and scripts
├── patient_registry.php           ← Nurse patient profile management
└── PHP pages                      ← Login, triage, queues, records, and dashboards
```

No ZIP is required. Transfer the application folder directly using a trusted USB drive or private, access-controlled transfer. Do not use a public sharing link.

---

## STEP 1: Transfer files to new laptop

### Option A — USB stick / external drive (easiest)
1. Copy the application folder to a temporary location on the new computer (not `htdocs` yet):
   ```
   From this PC:  C:\xampp\htdocs\iopd_triage2\
   ```
2. Do not include any SQL dump or `includes\db_config.local.php` if present. Older project copies may still contain `database.sql`; exclude it.
3. Move the cleaned folder to this exact location:
   ```
   New laptop:     C:\xampp\htdocs\iopd_triage2\
   ```
   Do not put it inside another nested `iopd_triage2` folder. Browser URL path is `/iopd_triage2/`.

### Option B — Network / approved cloud drive
Transfer the application folder using an approved secure LAN share or private encrypted transfer. Do not use a public link.

Do **not** copy `C:\xampp\mysql\data` or import a database dump. The installer creates a fresh schema and new staff accounts, without patient or history records.

---

## STEP 2: On NEW laptop — install XAMPP (if not already installed)

1. Download XAMPP from `https://www.apachefriends.org/download.html`. Use a supported PHP 8.x release with the `mysqli` extension enabled.
2. Install → default path `C:\xampp\` is fine.
3. Open **XAMPP Control Panel** (`C:\xampp\xampp-control.exe`)
4. Next to **Apache**, click **Start** → turns green, shows port 80/443
5. Next to **MySQL**,  click **Start** → turns green, shows port 3306

✅ Both green? Continue.

---

## STEP 3: Install a fresh database

1. On the new laptop itself, open `http://127.0.0.1/iopd_triage2/install.php`. The installer is restricted to local access and cannot be run from another computer.
2. For a standard XAMPP setup, the installer defaults to database host `127.0.0.1`; use MySQL user `root`, leave the MySQL password blank unless you set one, and use database name `iopd_triage2`.
3. Enter a password of at least 8 characters for each of the four accounts: Nicole's monitoring account (`nicole@gmail.com`, displayed as Admin after its first application access), Super Admin (`dnkhim@gmail.com`), Doctor (`chene.e.liong@gmail.com`, ER department), and Nurse (`lesporzado@gmail.com`). Passwords are hashed before storage.
4. Click **Install Now** and wait for the successful installation message.
5. After setup, delete `install.php`, `migrate_schema_v2.php`, and `migrate_er_tables.php` from the destination copy. Do not import or transfer a database dump.

The installer creates the current application schema, including the registry, queue, DSS, GCS, temporary-case, referral, emergency, notification, and prescription-approval fields. It requires a new or empty database and safely resumes only a recognized, empty, incomplete iOPD setup. It refuses to modify a database containing records, unrelated tables, or an incompatible schema. This option starts with no patient or activity records. On an existing installation, the runtime schema check removes the obsolete sick-leave table if it exists.

Synthetic historical reporting data is not installed automatically. For a separate, disposable test installation only, configure its database name to end in `_demo` or `_test`, verify the local database settings point to that test database, then run from the project folder:

```
C:\xampp\php\php.exe seed_synthetic_2025.php --seed-synthetic-2025 --confirm
```
The script is CLI-only, inserts synthetic 2025 report samples, refuses other database names, and prevents duplicate sample runs. Do not run it against a live or patient-data database.

The installer requires a valid session token. If setup is interrupted after creating tables, retry with the same database only when it contains the installer's recognized iOPD tables and every table is empty; the installer will resume the schema setup. If the database contains records, unrelated tables, or an incompatible schema, stop and use a new empty database rather than deleting or importing data.
The migration scripts are also local-only and require an explicit confirmation. They are for upgrading an existing installation, not for this clean transfer.

---

## STEP 4: Check the database connection

The installer saves the new computer's database settings to this protected local file:
```
C:\xampp\htdocs\iopd_triage2\includes\db_config.local.php
```

Do not copy this file from the old computer or share it; it contains local database credentials. For non-default database settings, use the installer fields or the server-side `IOPD_DB_HOST`, `IOPD_DB_USER`, `IOPD_DB_PASS`, and `IOPD_DB_NAME` environment variables.

The installer connects using the submitted settings and creates or selects the database. It proceeds only when the database is empty or contains recognized iOPD tables with no records that can be safely resumed; it refuses databases with records, unrelated tables, or incompatible schemas. Reaching the **Installation Complete** screen confirms the connection, schema, and initial accounts were created. Then sign in using the next step to verify the application can read the configured database. If setup fails, check that MySQL is running and verify the host, database name, user, password, and required database permissions locally; do not send credentials or copy the local configuration file.

---

## STEP 5: Open and verify the system

1. Browser → `http://127.0.0.1/iopd_triage2/login.php`
2. Sign in as `dnkhim@gmail.com` using the new password set during installation.
3. Confirm all four initial accounts are active and approved; verify the Doctor is assigned to ER.
4. Passwords are local application passwords; email addresses are not verified with Google. Share passwords only through an approved private channel.
5. Do not run `install.php` again after a successful setup. It can resume only a recognized, empty, incomplete iOPD setup; databases containing records or unrelated tables are refused.
6. Confirm `data\philippines_address.json` is present and address lookup works.

---

## STEP 6: Post-transfer checklist (do these on new laptop)

- [ ] Apache + MySQL both green in XAMPP Control Panel
- [ ] `http://127.0.0.1/iopd_triage2/login.php` loads
- [ ] Fresh installation completed on a new, empty database; no database dump or old MySQL data directory was imported
- [ ] Installer reported successful database connection/schema setup; login succeeds against that database
- [ ] Notifications table and its read-status index exist in the fresh schema
- [ ] Super Admin signs in successfully with the new password set during installation
- [ ] Initial accounts are active; Nicole's monitoring account is displayed as Admin and can review submitted records. Confirm that account management is available through the Super Admin account
- [ ] Super Admin can add a department after confirming the password in the popup; active departments appear in doctor account selectors
- [ ] Department edits, deactivation/reactivation, search, status filtering, and 10-row pagination work; deactivation preserves existing assignments and records
- [ ] Admin and Super Admin navigation contains no Sick Leave page
- [ ] Manage Users contains no Sick Leave label or action
- [ ] The fresh schema contains no `staff_sick_leave` table
- [ ] Manage Users status filter contains Active and Inactive only
- [ ] Manage Users shows no more than 20 rows per page and pagination works when more results exist
- [ ] Doctor account is assigned to ER
- [ ] Doctor sees and can update only records from the assigned department; direct links and API requests to other departments are denied
- [ ] Nurse triage has no department override or diagnostic-service selection
- [ ] Doctor can save separate diagnosis, assessment notes, tests/procedures, and prescription fields
- [ ] Unapproved prescription cannot be printed; edited prescription loses approval; approved prescription prints with Doctor identity/time on a single page
- [ ] Annual and custom-date reports show monthly and department totals, and CSV export matches the selected period
- [ ] Synthetic 2025 seeder refuses web execution and databases not ending in `_demo` or `_test`; run only against a separate test database
- [ ] No patient, patient registry, triage, queue, or audit records were imported
- [ ] Address lookup loads; light and dark modes render properly
- [ ] Triage page opens
- [ ] Use **synthetic test data only**; do not enter a real patient's information just to test the transfer
- [ ] DSS displays available-data recommendation/trigger reasons, response time, and nurse-review status
- [ ] Nurse DSS category override can be entered and appears on the saved record
- [ ] An unidentified emergency test case saves with a `TEMP-...` ID and no placeholder patient identity
- [ ] Nurse reconciliation can link that test encounter to an identified patient while preserving the temporary case ID
- [ ] Emergency test case has no queue number; Urgent and Non-Urgent test cases receive unique daily `U-###` and `N-###` tickets
- [ ] Emergency Queue shows patient name, classification, MEWS score, time assessed, and details, without a regular queue number
- [ ] Urgent / Non-Urgent Queue shows queue number, patient name, classification, waiting time, current status, and details
- [ ] Emergency cases are highlighted and bypass regular calling
- [ ] Call Next selects the earliest waiting Urgent patient first, then the earliest waiting Non-Urgent patient, and marks that patient Called
- [ ] Queue order is FIFO by triage completion time within each classification; MEWS/DSS does not silently change the nurse's final classification
- [ ] Patient Log is separate from Patient Queue, has no queue ticket display/filter, and preserves search, date filter, CSV export, and View
- [ ] Waiting counts for Urgent and Non-Urgent are correct
- [ ] Saved test record is visible in the appropriate records and queue views
- [ ] From an active non-emergency OPD consultation, transfer to ER with a reason; confirm the Doctor selector is hidden, the encounter becomes Emergency, its regular queue entry is closed, and a Pending ER Queue entry is created
- [ ] Confirm the ER referral reason appears in patient referral history and a Pending classification event is recorded in `emergency_queue_events`; the ER Doctor can see the case while the OPD Doctor cannot access the Emergency Queue
- [ ] Confirm the migration marker `mews-user-vital-ranges-v6-restore` exists after application schema initialization; do not copy the existing local database or patient records to the destination
- [ ] Nurse **Patient Registry** opens and can add and edit a synthetic patient profile
- [ ] Patient Registry profile fields align at desktop and mobile widths; each row offers only an Edit action
- [ ] Shared typography is readable in light and dark modes on desktop and a narrow/mobile viewport
- [ ] GCS total is calculated only from scored Eye, Verbal, and Motor responses; if GCS is not fully assessed, all components remain unscored and the limitation is documented in clinical notes
- [ ] Nurse confirmation and category override reason are saved with the original recommendation
- [ ] Vital cards are equal-height and aligned at desktop, tablet, and phone widths
- [ ] Vital measurements accept values within the documented minimum/maximum ranges and reject values beyond them; weight and height may be left blank
- [ ] Patient Registry search, add/edit form, and empty/no-match guidance display correctly
- [ ] Patient Log, Patient Queue, Patient Registry, All Records, Manage Users, and My Patients remain usable on narrow screens; All Records still prints correctly
- [ ] DSS Category 1 uses the emergency workflow; Category 3 is urgent; Category 5 is non-urgent OPD
- [ ] Delete installer and migration scripts from the destination copy after setup; confirm no SQL dump or old local database configuration was transferred
- [ ] Use dummy records only, then remove those dummy records through the application if appropriate

---

## Troubleshooting

| Problem | Fix |
|---|---|
| `HTTP 404 / Object not found` browsing `/iopd_triage2/` | Confirm the project is directly at `C:\xampp\htdocs\iopd_triage2\`, not nested an extra level. URL: `http://127.0.0.1/iopd_triage2/login.php`. |
| Installer says saved database settings cannot be reached | Start MySQL in XAMPP, then enter the new computer's database host, username, password, and an empty database name in the installer. Do not copy `includes\db_config.local.php` from the old computer. |
| `DB connection failed: Access denied for user 'root'@'localhost'` | Verify Apache/MySQL are running and use the database settings saved by the installer in `includes\db_config.local.php`. If installation was interrupted, retry only against the same recognized iOPD schema if all its tables are empty; otherwise choose a new empty database name. |
| White screen / PHP fatal errors | Check `C:\xampp\apache\logs\error.log` and the XAMPP PHP configuration. Confirm PHP 8.x and `mysqli` are enabled. Avoid enabling public error display on a network-facing server. |
| Login page loads, but wrong password | Use the password set for that account during fresh installation. If it is unavailable, use the application's password-reset procedure. |
| Analyze or save returns an error | Check `C:\xampp\apache\logs\error.log` and verify the database connection and schema. Do not retry with real patient information until the problem is resolved. |
| Address lookup is empty | Confirm `data\philippines_address.json` exists and was copied completely. |
| Different timezone from old laptop | `includes\config.php` defaults to `Asia/Manila`; change it only if the facility uses a different timezone. |

---

## Before handing over the new computer

- Keep the system local to the facility network unless it has been reviewed and secured for remote access. Do not expose XAMPP/phpMyAdmin or this application directly to the public internet.
- Remove `install.php`, `migrate_schema_v2.php`, and `migrate_er_tables.php` from the destination copy after setup. Confirm no SQL dump or old local database configuration was transferred.
- Change any shared/default staff passwords and deliver credentials privately. Restrict access to the computer, project folder, and MySQL account.
- If real clinical records must be transferred, use the facility-approved, encrypted backup/restore process with authorization. This guide's SQL file is **not** a patient-data backup.

Start Apache and MySQL, copy the application code without database dumps or local credentials, install a fresh empty database, complete the synthetic-data checks, and remove installer/migration scripts from the destination after setup.
