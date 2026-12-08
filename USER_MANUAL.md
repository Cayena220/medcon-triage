# MEDCON Triage System User Manual

**For:** Administrators, Nurses, and Doctors  
**System:** MEDCON / iOPD Triage System  
**Local URL:** `http://127.0.0.1/iopd_triage2/login.php`

For a clean installation on a different Windows PC, follow the [Complete Laptop Transfer Guide](./COMPLETE_TRANSFER_GUIDE.md). It installs a fresh database and does not migrate existing records.

## 1. Sign in and basic navigation

1. Open the system URL in a browser on the computer running the application.
2. Sign in with your registered Gmail-format address and local system password.
3. Use the left navigation to open the pages available to your role.
4. Use **Sign Out** when finished. The theme control near the bottom of the navigation switches between light and dark display.

The Super Admin creates Nurse and Doctor accounts. Gmail-format validation does not verify ownership of a Gmail mailbox, and sign-in does not use Google OAuth.

## 2. Administrator guide

### Dashboard

Open **Dashboard** as an Admin and choose a report date. The daily report shows triaged patients, open emergency cases, completed encounters, department activity, and common presenting complaints. Select **View Daily Records** to open the case list for that date.

### Audit log

As Super Admin, open **Audit Log** to review staff activity. Clinical events show the action, staff member, and time. Patient identifiers and clinical details are hidden. Search by user or activity details, and filter by user, action, and date range. The log reflects recorded events from the time each event was added; it does not reconstruct older activity that was not previously logged.

### Analytics and reports

Open **Analytics / Reports** for monthly triage volume, classification distribution, peak arrival hours, and patient volume by department. Select a year to review January through December, or enter a custom start and end date. Nicole's monitoring account (`nicole@gmail.com`) is displayed as **Admin** in the sidebar, and can view reports and submitted cases in read-only mode. Other Admins can also view reports. The Super Admin works in Manage Users, Manage Departments, and Audit Log. Use **Full CSV Report** to download the selected period; draft records are excluded.

An optional synthetic reporting-data seeder is provided for testing only. It runs from the command line and refuses databases that do not end in `_demo` or `_test`; never point it at a live database.

### Set up Nurse, Department Nurse, and Doctor accounts

1. Open **Manage Users** from the Super Admin navigation.
2. In **Add New User**, enter the staff member's full name, Gmail-format address, and a password of at least 8 characters.
3. Choose **Nurse**, **Department Nurse**, or **Doctor**.
4. For a Doctor or Department Nurse, select an active department. A Department Nurse can also be linked to a doctor in that department. To give an existing Nurse department duties, open the account profile and change **Nursing Role** to **Department Nurse**.
5. Select **Add User**. The new account appears in the user list.
6. Give the staff member their sign-in details securely; do not send passwords in an exposed channel.

Use a unique email address for each account. The system checks the email format but does not confirm that the address belongs to that person.

### Manage existing accounts

Choose **Edit** beside an account to open its profile. Save profile changes by entering your current administrator password. Use the account controls inside the profile to activate or deactivate the account, or change its password; these actions also require your administrator password. A deactivation requires a reason, which is recorded in the activity log. New passwords must be at least 8 characters. A deactivated account cannot sign in.

The system prevents the Admin from deactivating their own account.

### Manage departments (Super Admin)

1. Open **Manage Departments**.
2. Enter a department name and click **Add Department**. Confirm the Super Admin password in the popup to add it.
3. Use **Edit** to rename a department. Renaming a built-in department changes its display name while preserving its internal code and existing assignments.
4. In the Edit dialog, use the status control to deactivate or reactivate a department. Inactive departments remain in existing records and assignments but are not offered for new assignments.
5. Search or filter the directory. It shows 10 departments per page with Previous/Next navigation.

### Transfer or refer a patient

During an active consultation, use **Transfer / Refer Patient** to choose a department and enter the reason. The destination Department Nurse assigns the next doctor for a regular referral. Referrals to ER go directly to the Emergency Queue. The system keeps the referral details in the record and activity log.

### Review submitted records

1. Open **All Records**.
2. Search by patient name or complaint, or filter by classification.
3. Use the page links to move through results.
4. Select **View** to open a record. Admin access is read-only and covers active and completed cases. Doctors enter and review diagnoses in the Doctor interface.
5. Use **Print** when a paper copy is required and permitted by local policy.

The dashboard and record pages contain patient information. Follow the facility's privacy and record-handling policies.

## 3. Nurse guide

### Start a new triage

1. Open **Patient Information** in the Nurse sidebar. It opens the **New Patient Triage** form directly.
2. If the patient may already be in the registry, select **Lookup Returning Patient** and search by name or hospital MRN. Select the matching patient to fill the available information. If no match is appropriate, start a new patient record.
3. Enter the patient's name, date of birth, and sex. Choose the birth year directly, then select the month and day. The date of birth must be between January 1, 1900 and today; future and invalid calendar dates are rejected. Age is calculated from the date of birth. If the patient is unidentified and has no relatives, select **Unidentified emergency patient**; a temporary case ID is created and identity fields are deferred.
4. Complete the address fields if available in order: choose a region, then its province, city/municipality, and barangay, followed by the street/house/landmark. Each location list becomes available after the preceding selection.
5. Enter the measured vital signs within their allowed ranges: systolic BP 40–300 mmHg, diastolic BP 20–200 mmHg, heart rate 20–250 bpm, temperature 25–45 °C, SpO₂ 0–100%, respiratory rate 1–100/min, weight 0.1–500 kg, and height 20–250 cm. Weight and height are not required; their example values are hints, and BMI is calculated when both measurements are entered. Values outside the listed ranges are rejected.
6. Review the on-screen vital-sign indicators: BP labels follow these thresholds, with higher-pressure labels checked first: Elevated at 120–129 systolic with diastolic below 80; Stage 1 Hypertension at 130–139 systolic or 80–89 diastolic; Stage 2 Hypertension at 140 or higher systolic or 90 or higher diastolic; and Severe Hypertension above 180 systolic or above 120 diastolic. Low BP is shown at 90/60 or below; Stage 1 Hypotension (Mild) at 85/55 or below; Stage 2 Hypotension (Moderate) at 80/50 or below; and Stage 3 Hypotension (Severe) at 70/40 or below. HR 40 or below is labeled Bradycardia. Temperature 33–34 °C is labeled Hypothermia, 36.5–37.5 °C Normal, and 38–43 °C Fever / Hyperthermia; other entered temperatures are marked for review. RR 12–20/min is labeled Normal; RR below 12/min is labeled Bradypnea. These vital-sign labels are unchanged by the MEWS scoring bands.
   The DSS department knowledge also covers OPD, ER, OR, Internal Medicine (IM), General Surgery (GS), Pediatrics (PEDIA), OB/GYN, Orthopedics (ORTHO), and ENT. Emergency red flags route to ER; pregnancy and labor route to OB/GYN or DR; fractures and bone/joint complaints route to ORTHO; ear, nose, and throat complaints route to ENT; scheduled operative cases route to OR; adult medical diseases route to IM; and children route to PEDIA.
   The DSS also applies hospital-style clinical red flags in the reported complaint and history, including chest pain, severe breathing difficulty, unresponsiveness, seizures, stroke signs, major trauma, severe bleeding, critical vital signs, late pregnancy, obstetric bleeding or labor, and other high-risk presentations. These rules support rather than replace the nurse or doctor's final clinical decision and should be aligned with the facility's approved Emergency/triage protocol. There is no numeric pain-scale assessment.
7. Enter the primary complaint, duration, onset type, and additional history or notes. The DSS uses symptom duration and onset alongside other clinical findings; duration does not override abnormal vital signs or direct clinical red flags.
8. Select **Submit for Triage Analysis**. If required information is missing or invalid, the form highlights all affected fields and goes directly to the first issue without a popup. Correct it and submit again to be guided to the next issue. Each highlight clears when its field is corrected; submission is allowed only after all required information is valid.

### Review the decision-support result

GCS is optional. Leave all three responses blank if it is not assessed. When entered, select a scored standard response for Eye Opening, Verbal Response, and Motor Response; the total is calculated only when all three responses have numeric scores. If a component cannot be assessed, leave GCS unscored and document the limitation in the clinical notes.

MEWS uses five parameters: respiratory rate, SpO₂, temperature, pulse, and systolic blood pressure. The configured scoring bands are RR ≤8: 3, 9–11: 1, 12–20: 0, 21–24: 2, ≥25: 3; SpO₂ ≤84: 3, 85–89: 2, 90–92: 1, ≥93: 0; temperature ≤35.0 °C: 3, 35.1–36.0: 2, 36.1–36.4: 1, 36.5–37.5: 0, 37.6–39.0: 1, ≥39.1: 1; pulse ≤40: 2, 41–50: 1, 51–100: 0, 101–110: 1, 111–129: 2, ≥130: 3; systolic BP ≤70: 3, 71–80: 2, 81–100: 1, 101–199: 0, ≥200: 1. RR scores change without changing the vital-sign labels; temperature 36.5–37.5 °C contributes zero. The total is color-coded green for 0–2, amber for 3–4, and red for 5 or higher. A total of 3 or higher prompts clinical review; abnormal vital-sign warnings are shown separately even when the total is lower. MEWS supports assessment and does not determine the final triage classification.

The result panel displays the DSS recommendation or nurse-review status, final category, response time, GCS, MEWS, trigger reasons, suggested department, and any review flag. Supported automatic triggers are:

- **Category 1 — Immediate / Resuscitation:** GCS below 9 or SpO₂ below 90%.
- **Category 2 — Emergent:** GCS 9–12, unless a higher-urgency finding places the patient in Category 1.

A GCS of 13–15 does not by itself assign a category. If no Emergency or Urgent trigger is found and MEWS is in its lower band (0–2), the DSS recommends **Non-Urgent**. An elevated MEWS (3 or higher) without a specific Emergency or Urgent trigger remains flagged for nurse review. ABCD findings are not collected or inferred from vital signs. The user-facing classifications are **Emergency**, **Urgent**, and **Non-Urgent**; the system retains its existing internal five-level scoring and queue priority to preserve routing behavior. Category 1–2 cases use the emergency workflow.

This rules-based DSS supports triage and is not a diagnosis or a replacement for clinical judgment, repeat assessment, or approved facility protocols. Nurses and doctors must review the patient and follow local emergency procedures.

### Confirm or save

- The department recommendation is generated by DSS. Nurses do not override the department or choose laboratory tests/procedures; the Doctor records assessment-based test recommendations during consultation.
- If an automatic category is provided and accepted, a separate nurse selection and confirmation are optional. If elevated MEWS leaves the category undetermined, select the final classification, document the reason, and confirm it.
- For an emergency, follow the facility's emergency procedures immediately. Use **Alert ER Now** when displayed to submit the ER alert; that action records the alert confirmation.
- For an Urgent or Non-Urgent triage, select **Save & Send to Department Nurse**. The confirmation shows the ticket number and destination department. Emergency arrivals go directly to ER.
- Use **Save Draft** to save an incomplete draft. A draft has no triage classification, MEWS score, department assignment, or queue entry until a Nurse completes and submits the assessment.
- Use **Clear** to clear the form after confirming the prompt.
- For an unidentified patient, open the saved triage record and use **Reconcile Patient Identity** when identity is established. The generated temporary case ID remains on the encounter for reference.

### Patient Log

Open **Patient Log** to review triage records. Assessment-pending drafts have no assigned classification or queue entry; Nurses can select **Resume Draft** to complete them. Use the date and classification filters, select **View** for a record, and use **CSV** to export records for the selected date. Handle exported files as confidential patient information.

Open **Patient Registry** to search and manage reusable patient profiles, including contact details, identifiers, allergies, and medical history. Select **Add Patient** to create a profile, select a patient name to view its profile, and use **Edit** to update it. If no profiles match the search, check the spelling or use another name or ID; clear the search to return to the full list.

### Patient Queue

Open **Patient Queue** and choose one of the two queue buttons:

- **Emergency Queue** shows active emergency cases. They have no regular queue number (`—`) and bypass regular calling.
- **Urgent / Non-Urgent Queue** shows both regular classifications in one table. Urgent is called first; patients within each classification follow FIFO order.

The Emergency table is different: it shows patient name, Emergency classification, MEWS score, time assessed, and a **View details** link. It does not show a queue number, waiting time, or regular queue status. The Urgent / Non-Urgent table shows queue number, patient name, triage classification, waiting time, current status, and a **View details** link. Daily Urgent numbers use `U-001`, `U-002`, and so on; Non-Urgent numbers use `N-001`, `N-002`, and so on. The regular queue button also shows Urgent and Non-Urgent waiting counts.

## 4. Doctor guide

### Work from the Doctor Queue

Open **Patients** or the Doctor queues to see your assigned cases and any Emergency cases your department handles.

- Regular patients appear after the Department Nurse assigns them to you. Assignment checks also apply when opening a direct record link.
- Doctors assigned to **OPD** use only the Urgent and Non-Urgent queues; Emergency Queue is hidden and direct access is denied.
- Doctors assigned to **ER** see the Emergency Queue instead of the Urgent and Non-Urgent queue links; opening a regular-queue URL redirects them to Emergency Queue.
- Emergency arrivals trigger a separate alert. Proceed directly to the ER; do not call or queue Emergency patients from Doctor Queue.
- Use the **Urgent** and **Non-Urgent** queue views to filter regular consultations.

Review the displayed patient, complaint, waiting time, DSS category, and MEWS before starting the consultation.

### Assess a patient

1. After the Department Nurse calls the patient, select **Start Consultation**. Use **Refresh queue** to see recent assignments and calls.
2. Review the patient's demographics, recorded vital signs, complaint/history, pain assessment, triage classification, risk signals, MEWS breakdown, and department recommendation.
3. Enter a separate diagnosis, assessment notes, recommended laboratory tests/procedures, and prescription or plan.
4. Select the appropriate disposition: OPD, Admit, ER Referral, Discharged, or For Labs.
5. Select **Save Notes** to save the assessment. Use **Approve Prescription** after reviewing the prescription; editing it later clears the approval. **View Patient Result** opens the triage record in a new tab without requiring prescription approval. Use **Return to Consultation** there to edit notes or approve the prescription.
6. If a prescription is present, approve it before selecting **Complete & Return to Queue**. This completes the triage record and queue entry.

Use **My Patients** to view active patients and completed records under **Archived (Done)**. Select **Continue** for an in-progress encounter or **View** to inspect a record. If the assigned Doctor needs to add or approve a prescription after completion, open the archived record and select **Edit / Approve Prescription**. The encounter returns to the active consultation queue and must be completed again after the prescription is handled.

### Department Nurse queue and visit summaries

Open **Department Queue** to review patients awaiting assignment. Select a doctor in your department using the displayed workload and your knowledge of who is available. Cases stay in the inbox until assigned.

In a doctor's queue, select **Call Next Patient** when the doctor is ready. The queue calls Urgent patients first and uses ticket time within each classification. Use **On Hold**, **No Show**, and **Return to queue** to manage called tickets. An active nurse linked to the doctor covers their queue. When the doctor has no active linked nurse, another Department Nurse in that department can cover it.

Use **Visit Summaries** to print completed visits for the doctors you cover. The summary includes the prescription after the treating doctor approves it.

## 5. Department abbreviations

| Code | Department |
|---|---|
| OPD | Outpatient Department |
| ER | Emergency Room |
| DR | Delivery Room |
| IM | Internal Medicine |
| GS | General Surgery |
| PEDIA | Pediatrics |
| OB/GYN | Obstetrics and Gynecology |
| ORTHO | Orthopedics |


## 6. Important safety and account notes

- This system provides rules-based decision support. It does not diagnose patients and should not be the sole basis for clinical decisions.
- The urgency thresholds and workflow must be reviewed and approved by qualified clinical staff before use in patient care.
- In an emergency, follow facility protocols and obtain immediate clinical assessment; do not delay care while using the application.
- Passwords are local application passwords. The application stores password hashes; passwords are not available to be decrypted or displayed.
- Sign out when leaving a shared workstation. Keep patient information and CSV exports restricted to authorized personnel.
- If a login is rejected, check the email address, password, and account activation status with the Admin. After repeated failed attempts, login is temporarily rate-limited.
