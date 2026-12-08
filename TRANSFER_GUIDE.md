# Transfer to a New Windows PC (Clean Database)

This procedure copies the application, not the existing patient or triage data. The installer creates a new, empty database on the new PC.

For the full transfer checklist and LAN security requirements, see [COMPLETE_TRANSFER_GUIDE.md](./COMPLETE_TRANSFER_GUIDE.md).

## Before transfer

- Use `http://127.0.0.1/iopd_triage2/` only on the Windows computer where Apache and MySQL are running. `127.0.0.1` means the local server; it does not work to open the application from another computer.
- Before setup, open `http://127.0.0.1/iopd_triage2/install.php` directly on the new host computer. Do not type `localhost` for the browser URL because staff and transfer documentation must consistently use `127.0.0.1`.

- Choose the new PC that will host Apache, PHP, and MariaDB/MySQL. It must remain on whenever staff use the system.
- Install XAMPP on that PC and start Apache and MySQL from the XAMPP Control Panel.
- Keep the existing PC and its database unchanged until the new installation has been checked.
- Use a trusted, access-controlled LAN. Do not configure router port forwarding.

## Copy the application files

1. Copy the complete `iopd_triage2` application folder to a temporary location on the new PC, not `htdocs` yet. Keep required folders such as `assets`, `data`, `includes`, and `js`; the logo and address lookup files are needed by the app.
2. Do not copy any SQL database dump or the MySQL data directory. This is a fresh install and includes no patient or triage history. The current source intentionally has no `database.sql`; exclude that file if copying from an older project folder.
3. Do **not** copy `includes\db_config.local.php` if present; it contains the old PC's database connection settings. The installer creates a new local configuration on the new PC.
4. Move the application folder to `C:\xampp\htdocs\iopd_triage2`. Do not add an extra nested `iopd_triage2` folder.

## Install a clean database

1. On the new PC itself, open `http://127.0.0.1/iopd_triage2/install.php`.
2. The installer defaults to MySQL host `127.0.0.1`; enter the new PC's MySQL credentials and a new, empty database name. For standard XAMPP, the MySQL username is often `root`; use the password configured on that PC.
3. Enter new, strong passwords for the four initial accounts shown by the installer: Nicole (reports-only account displayed as Admin after first application access), dnkhim (Super Admin), Lesporzado (Nurse), and Chene (Doctor, ER). Their email addresses are preset; the installer asks you to enter their passwords.
4. Run installation. It creates the application tables, initial accounts, and database configuration. If setup is interrupted, it can resume only when the database contains recognized iOPD tables and every table is empty; it stops rather than modifying records or unrelated tables.
5. After successful installation, delete `install.php`, `migrate_schema_v2.php`, and `migrate_er_tables.php` from the copied application folder.
6. Open `http://127.0.0.1/iopd_triage2/` on the new PC and sign in. Use Manage Users to create any additional staff accounts with unique credentials.

The installer's success screen confirms that the MySQL connection, schema, and initial accounts were created. Sign in to verify the app can use the configured database. The fresh database includes triage, queue, audit, emergency, notification, referral, and registry tables, but contains no transferred patient history.
If the database contains records, unrelated tables, or an incompatible schema, stop and choose a new empty database; do not delete or overwrite data. An interrupted install can resume only when it finds recognized iOPD tables with no records.

Do not send passwords in chat or store them in this guide. Keep database credentials local to the server PC.

The installer creates four initial accounts (Nicole's reports-only account displayed as Admin, Super Admin, Nurse, and Doctor assigned to ER) and asks for new passwords. Do not reuse or transfer the old computer's database account hashes.

On the Super Admin account, **Manage Departments** supports adding departments with password confirmation, editing names, deactivating/reactivating departments, search, status filtering, and 10-row pagination. Active custom departments are offered for new doctor assignments and referrals; deactivation preserves existing assignments and records.


The latest application separates Patient Queue from Patient Log. Emergency and Urgent / Non-Urgent are selectable queues with different tables. Emergency shows patient name, classification, MEWS score, time assessed, and details, without a regular queue number. The regular table shows queue number, patient name, classification, waiting time, current status, and details. It assigns daily `U-###`/`N-###` tickets only to Urgent/Non-Urgent patients and calls Urgent FIFO before Non-Urgent FIFO. Emergency patients bypass regular calling. Patient Log remains a searchable record history without queue controls or ticket numbers.

The current respiratory-rate MEWS scores are ≤8: 3, 9–11: 1, 12–20: 0, 21–24: 2, and ≥25: 3; the vital-sign labels remain unchanged. Existing databases apply a one-time, versioned MEWS recalculation; back up and validate an existing database update on a separate test copy before deployment. Approved prescriptions print with the approving Doctor and timestamp using the local Inter font and A4 print layout.

## Connect staff laptops

1. Give the server PC a stable LAN address (preferably a router DHCP reservation).
2. Secure Windows Firewall and restrict web access to the trusted site LAN. MySQL port 3306 should not be reachable from staff laptops or other networks.
3. Configure HTTPS with a certificate trusted by the staff devices before sending passwords or patient information.
4. From a laptop on the same trusted LAN, open `https://<server-lan-address>/iopd_triage2/` after HTTPS is configured. Until then, use only synthetic test data on the LAN.

## Verify before real use

- Test sign-in for each role and confirm permissions.
- Run the workflow and interface checks in [TESTING_CHECKLIST.md](./TESTING_CHECKLIST.md) using synthetic data.
- Ask a qualified clinician to validate the triage rules, recommendations, overrides, and emergency procedures against current facility protocols.
- Back up the new database and application files, then test restoring the backup.
- Do not use real patient data until network security, HTTPS, restore testing, and clinical sign-off are complete.

## Important

The application folder URL redirects to the login page, and directory browsing is disabled. The installer is restricted to local access; run it in a browser on the new server PC, not from a laptop.
