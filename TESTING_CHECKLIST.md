# iOPD LAN Workflow and Clinical Validation Checklist

## Safety and test setup

- [ ] Run workflow tests only on a separate, clean test installation.
- [ ] Use synthetic names, dates, and measurements only; do not enter real patient information.
- [ ] Keep the current database unchanged.
- [ ] Record the app version, test date, tester, client device, and browser.
- [ ] Create separate test accounts for each role being checked.

## Technical workflow tests

For each item, record **Pass**, **Fail**, or **Blocked**, and note the test record ID (synthetic only) and any issue.

- [ ] Run `C:\xampp\php\php.exe tests\workflow_regression_test.php`; confirm the MEWS boundaries, endorsement-name fallback, and SpO₂ validation checks pass.
- [ ] On a clean test installation, confirm the installer connects to MySQL, creates the schema and starter accounts, and refuses to overwrite a database that already contains tables.
- [ ] Verify the fresh schema includes notifications, audit log, triage referrals, Emergency Queue and event history, registry, triage, queue, and queue-counter tables; confirm there is no sick-leave table and the login page can use the configured database.
- [ ] Sign in and sign out with each role; confirm each role reaches only its permitted pages and actions.
- [ ] Confirm Nicole's `nicole@gmail.com` account is displayed as Admin and can open the Dashboard, analytics, aggregate CSV, and submitted records in read-only mode. Confirm user management is restricted to Super Admin.
- [ ] Confirm Super Admin can add a department after entering its name and confirming the password in the popup; verify active custom departments appear in Doctor department selection and referral destinations. Confirm Super Admin cannot open patient pages or exports and the audit log conceals clinical details.
- [ ] Edit and deactivate/reactivate a department; verify the Edit dialog exposes the status control, existing assignments/records remain intact, and inactive departments are excluded from new selections.
- [ ] Confirm department search/status filters work and the directory shows 10 rows per page with working Previous/Next navigation.
- [ ] Confirm annual reporting shows January–December; custom date ranges filter monthly, classification, peak-hour, department, summary, and CSV data consistently.
- [ ] Confirm the synthetic 2025 seeder runs only by CLI with both opt-in flags and only when the configured database ends in `_demo` or `_test`; do not run it on a live database.
- [ ] Try patient registration with valid data; confirm the profile saves and can be found again.
- [ ] Submit incomplete or invalid patient and vital-sign data; confirm clear validation feedback and focus on the field needing correction.
- [ ] Submit a complete test triage assessment; record the displayed recommendation and confirm it follows the approved test case.
- [ ] Review the nurse final classification, confirmation requirement, and override-reason requirement.
- [ ] Confirm the nurse's final classification remains separate from the DSS/MEWS recommendation and is not changed automatically by MEWS alone.
- [ ] With vitals (120/80, HR 75, RR 12–14, temperature 37, SpO₂ 99) and no other urgent/emergency trigger, confirm MEWS is 0 and DSS recommends Non-Urgent without nurse review.
- [ ] Verify RR ≤8 scores 3, RR 9–11 scores 1, RR 12–20 scores 0, RR 21–24 scores 2, and RR ≥25 scores 3; check boundary values and totals.
- [ ] Confirm RR 12–20/min retains its existing `Normal` vital-sign label; only the MEWS score bands change.
- [ ] On a disposable test copy of an existing database, back up first and verify the versioned MEWS migration recalculates saved MEWS component/total and priority scores once; confirm a subsequent request does not rerun it.
- [ ] Confirm elevated MEWS (3+) without a specific Emergency/Urgent trigger still requests nurse review.
- [ ] Exercise the emergency alert flow with a clinician-approved test case; confirm the alert and resulting record appear as expected.
- [ ] Save synthetic Emergency, Urgent, and Non-Urgent cases; confirm Emergency displays `—` for queue number and never enters regular calling.
- [ ] Confirm Urgent and Non-Urgent cases get unique, sequential daily `U-###` and `N-###` tickets respectively.
- [ ] Confirm Emergency Queue shows patient name, Emergency classification, MEWS score, time assessed, and details, without regular queue number, waiting time, or status columns.
- [ ] Confirm Urgent / Non-Urgent Queue shows queue number, patient name, classification, waiting time, current status, and details.
- [ ] Confirm both queues can be opened by clicking their controls and the Emergency queue highlights its entries.
- [ ] Submit regular triage and confirm it appears only in the destination Department Nurse's intake until assigned. Check IM, a department with no active doctors, and a cross-department assignment attempt.
- [ ] As the assigned doctor's Department Nurse, call next with waiting patients in both groups. Confirm it selects the earliest waiting Urgent patient first and then the earliest waiting Non-Urgent patient for that doctor.
- [ ] Confirm FIFO within each regular queue by triage completion time and that Call Next changes the selected patient's status to Called.
- [ ] Confirm queue statuses progress through Waiting, Called, In Consultation, and Completed using the supported workflow.
- [ ] Confirm Patient Log is separate from Patient Queue, has no queue number/filter, and preserves search, date filtering, CSV export, and View.
- [ ] Confirm saved triage records appear in the intended records and queue views with the expected patient and status.
- [ ] Confirm All Records omits the BP and HR columns in its compact listing while the complete clinical vital signs remain available in the record view.
- [ ] Confirm doctors cannot call patients or start a consultation before the Department Nurse calls. Open the called record as the assigned doctor, complete the visit, and verify the status is visible to the covering nurse.
- [ ] Assign Doctors to different departments; confirm their queue, patient list, alerts, direct record links, Emergency actions, and save API include only their own department.
- [ ] Confirm an OPD Doctor sees only Urgent and Non-Urgent queues, Emergency Queue is absent from navigation, and direct `emergency_queue.php` access is denied.
- [ ] Confirm an ER Doctor sees the Emergency Queue but not the Urgent/Non-Urgent queue links, and direct `doctor_dashboard.php` URLs redirect to Emergency Queue; confirm other departments retain their expected queues.
- [ ] Confirm Nurse triage has no department override or diagnostic test/procedure selector.
- [ ] Save Doctor diagnosis, assessment notes, test/procedure recommendations, and prescription independently and confirm the Doctor sees all four fields. Check that the diagnosis stays out of the Nurse record, returning-patient lookup, and exports.
- [ ] Start consultations from both Doctor queues and the My Patients list; verify **Back**, **View Patient Result**, and **Complete & Return to Queue** return to the correct queue and preserve its page when available.
- [ ] Save follow-up instructions in a Doctor consultation; confirm they persist after reload, appear in the patient record, and are included in CSV export.
- [ ] Confirm a submitted triage record shows the current nurse account name and triage submission time; drafts should not show as endorsed.
- [ ] Confirm recent history excludes drafts and shows prior classification, disposition, status, and referral history; Doctors must not see out-of-department encounters.
- [ ] From an active Doctor consultation with an unapproved prescription, confirm **View Patient Result** opens the triage record in a new tab without completing the encounter or requiring prescription approval; confirm **Return to Consultation** returns only the assigned Doctor to the edit/approval form.
- [ ] From a completed archived encounter, confirm only its assigned Doctor can reopen it with **Edit / Approve Prescription**, the encounter returns to the active queue, and it can be completed again after prescription approval.
- [ ] Confirm prescription edits or edits to associated assessment fields clear approval; unapproved prescriptions cannot print or complete the encounter.
- [ ] Approve a prescription as the Doctor. Confirm the Department Nurse covering that doctor can print it after completion. Check the printout for the approving doctor and timestamp, proper fonts, and readable A4 layout.
- [ ] Test returning-patient lookup and profile editing; confirm existing profile data is retained as intended.
- [ ] Check that account permissions prevent unauthorized edits or administrative actions.
- [ ] Confirm an Admin cannot deactivate an account without a reason, valid password, and CSRF token; verify the reason appears in the activity log and activation still works without a reason.
- [ ] Transfer an active non-emergency consultation to another department. Confirm the destination Department Nurse receives it for reassignment, its ticket is kept, and referral history and the audit log include the reason.
- [ ] From an active non-emergency OPD consultation, transfer to ER with a reason. Confirm the encounter becomes Emergency, the regular queue entry is closed, and a Pending Emergency Queue entry is created.
- [ ] Confirm the ER referral reason appears in patient referral history and a Pending classification event is recorded in `emergency_queue_events`; verify the ER Doctor can access the case and the OPD Doctor cannot access the Emergency Queue.
- [ ] Confirm referrals reject missing or oversized reasons, completed consultations, and emergency cases. Verify same-department referrals return to the Department Nurse for reassignment.
- [ ] Confirm audit entries are created for the actions that should be audited.
- [ ] Confirm Manage Users status filters show Active and Inactive only and paginate at 20 records per page when more results exist.
- [ ] Check the app on a laptop and a phone-sized viewport; verify controls, result details, alerts, and queues remain usable.
- [ ] Back up the test database and application files, then verify that the backup can be restored.

## Clinician review and sign-off

The qualified clinical reviewer should compare the system with the facility's current approved protocols. Do not invent expected classifications or response times for testing.

- [ ] Record the protocol name, version, and effective date used for comparison.
- [ ] Review each clinician-selected test case and its expected classification and response time.
- [ ] Verify how incomplete, conflicting, or out-of-range observations are presented.
- [ ] Review nurse confirmation, override reasons, and escalation/emergency procedures.
- [ ] Confirm recommendation text is clear and does not imply a diagnosis beyond the approved protocol.
- [ ] Document discrepancies, required corrections, and retest results.
- [ ] Record reviewer name, role/credentials, date, and approval decision.

## Release decision

- [ ] All required technical tests pass or have documented, accepted exceptions.
- [ ] Clinical reviewer has signed off on the approved protocols and test results.
- [ ] LAN access is restricted to the trusted site network; MySQL is not exposed to client devices.
- [ ] HTTPS, account security, and tested backup/restore procedures are in place before real patient data is used.
