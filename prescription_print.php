<?php
require_once 'includes/config.php';
requireLogin();
if(!isDepartmentNurse()){
    http_response_code(403);
    exit('Only the department nurse covering this doctor may print the visit summary.');
}
$triageId=(int)($_GET['id']??0);
if(!$triageId){
    http_response_code(400);
    exit('A valid patient record is required.');
}
$db=db();
$department=triageDepartmentSql();
$coverage=departmentNurseDoctorScopeSql('n','approver');
$stmt=$db->prepare("SELECT CASE WHEN tr.prescription_approved_by=tr.doctor_id AND tr.prescription_approved_at IS NOT NULL
            THEN tr.prescription ELSE NULL END AS prescription,tr.done_at,tr.disposition,tr.tests_procedures,tr.follow_up_instructions,
        p.first_name,p.middle_name,p.last_name,p.date_of_birth,p.age,p.sex,p.address,
        approver.full_name AS approver_name
    FROM triage_records tr
    JOIN patients p ON p.id=tr.patient_id
    JOIN users approver ON approver.id=tr.doctor_id AND approver.role='doctor'
        AND approver.is_active=1 AND approver.approval_status='approved' AND TRIM(approver.department)=$department
    JOIN users n ON n.id=? AND $coverage
    WHERE tr.id=? AND tr.status IN ('Done','Completed') AND tr.done_at IS NOT NULL
    LIMIT 1");
if(!$stmt){
    http_response_code(500);
    exit('Unable to prepare prescription lookup: '.clean($db->error));
}
$nurseId=(int)$_SESSION['uid'];
$stmt->bind_param('ii',$nurseId,$triageId);
if(!$stmt->execute()){
    http_response_code(500);
    exit('Unable to load prescription: '.clean($stmt->error));
}
$prescription=$stmt->get_result()->fetch_assoc();
$stmt->close();
if(!$prescription){
    http_response_code(409);
    exit('An approved summary is unavailable for this encounter.');
}
$patientName=trim(implode(' ',array_filter([
    (string)$prescription['first_name'],
    (string)$prescription['middle_name'],
    (string)$prescription['last_name']
],static function($part){return $part!=='';})));
$patientAge=calculatePatientAge($prescription['date_of_birth']??null);
if($patientAge===null&&(int)($prescription['age']??0)>0)$patientAge=(int)$prescription['age'];
$approvedTimestamp=strtotime($prescription['done_at']);
$approvedAt=$approvedTimestamp===false?'':date('M j, Y g:i A',$approvedTimestamp);
$issuedDate=$approvedTimestamp===false?'':date('M j, Y',$approvedTimestamp);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Prescription - <?= clean($patientName) ?></title>
  <link rel="stylesheet" href="css/fonts.css?v=<?= filemtime(__DIR__.'/css/fonts.css') ?>">
  <style>
    *{box-sizing:border-box}
    body{margin:0;padding:24px;background:#eef1f4;color:#111;font:15px/1.5 Inter,"Segoe UI",Roboto,Arial,sans-serif;-webkit-font-smoothing:antialiased}
    .sheet{width:210mm;max-width:100%;min-height:297mm;margin:0 auto;padding:8mm 7mm 12mm;background:#fff;border:1px solid #111;display:flex;flex-direction:column}
    .header{display:flex;align-items:center;justify-content:center;gap:4mm;border-bottom:1.5px solid #111;padding:0 0 5mm}
    .logo-wrap{position:relative;display:block;flex:none;width:30mm;height:27mm;overflow:hidden}
    .logo{position:absolute;left:50%;top:50%;width:52mm;height:52mm;max-width:none;object-fit:contain;transform:translate(-50%,-50%)}
    h1{font-size:27pt;line-height:1;margin:0;font-weight:800;letter-spacing:.01em;position:relative;top:1mm}
    .date-row{display:flex;align-items:baseline;gap:2mm;width:62mm;margin:17mm 0 0 auto}
    .date-row .field-value{min-width:42mm}
    .patient{margin-top:11mm;display:grid;gap:4mm}
    .field{display:flex;align-items:baseline;gap:2mm;min-width:0}
    .field-label{white-space:nowrap;font-size:14pt}
    .field-value{display:block;flex:1;min-width:0;min-height:1.35em;border-bottom:1px solid #111;padding:0 1mm 1px;font-size:13.5pt;line-height:1.25;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
    .patient-demographics{display:grid;grid-template-columns:1fr 1fr;gap:3mm}
    .prescription-area{flex:1;min-height:0;margin-top:10mm;overflow-wrap:anywhere}
    .rx-label{font-size:18pt;font-weight:700;margin-bottom:2mm}
    .rx-content{white-space:pre-wrap;overflow-wrap:anywhere;font-size:14pt;line-height:1.65}
    .approval{margin-top:auto;padding-top:5mm;font-size:9pt;line-height:1.4}
    .toolbar{text-align:center;margin:0 auto 20px}
    .toolbar button{padding:11px 18px;background:#1d4ed8;color:#fff;border:0;border-radius:9px;font:700 14px/1.2 Inter,"Segoe UI",Roboto,Arial,sans-serif;cursor:pointer;box-shadow:0 5px 14px rgba(29,78,216,.2)}
    .toolbar button:hover{background:#1e40af}
    .toolbar button:focus-visible{outline:3px solid #93c5fd;outline-offset:3px}
    @media(max-width:600px){body{padding:12px}.sheet{min-height:0;padding:20px 16px}.header{gap:12px}.logo-wrap{width:56px;height:50px}.logo{width:98px;height:98px}h1{font-size:25px}.field-label{font-size:13px}.field-value{font-size:12px}.date-row{width:min(62mm,100%)}.patient-demographics{grid-template-columns:1fr 1fr}.prescription-area{min-height:55vh}.rx-content{min-height:45vh}}
    @media print{
      @page{size:A4 portrait;margin:0}
      body{padding:0;background:#fff;font-size:11pt;line-height:1.4}
      .sheet{width:210mm;max-width:none;height:280mm;min-height:280mm;padding:8mm 7mm 12mm;border:1px solid #111;page-break-after:avoid;break-after:avoid}
      .prescription-area{margin-top:7mm;min-height:0}
      .rx-content{font-size:11pt;line-height:1.35}
      .toolbar{display:none}
      .sheet,.header,.date-row,.patient,.approval{break-inside:avoid;page-break-inside:avoid}
    }
  </style>
</head>
<body>
  <div class="toolbar"><button type="button" onclick="window.print()">Print visit summary</button></div>
  <main class="sheet">
    <header class="header">
      <span class="logo-wrap"><img class="logo" src="assets/medcon-logo.jpg?v=<?= filemtime(__DIR__.'/assets/medcon-logo.jpg') ?>" alt="MedCon logo"></span>
      <h1>MEDCON</h1>
    </header>
    <div class="date-row" aria-label="Completion date">
      <span class="field-label">Date:</span><span class="field-value"><?= clean($issuedDate) ?></span>
    </div>
    <section class="patient" aria-label="Patient details">
      <div class="field"><span class="field-label">Patient's Name:</span><span class="field-value"><?= clean($patientName) ?></span></div>
      <div class="patient-demographics">
        <div class="field"><span class="field-label">Age:</span><span class="field-value"><?= $patientAge===null?'':clean((string)$patientAge) ?></span></div>
        <div class="field"><span class="field-label">Sex:</span><span class="field-value"><?= clean((string)($prescription['sex']??'')) ?></span></div>
      </div>
      <div class="field"><span class="field-label">Address:</span><span class="field-value"><?= clean((string)($prescription['address']??'')) ?></span></div>
    </section>
    <section class="prescription-area" aria-label="Prescription">
      <div class="rx-label">Approved visit summary</div>
      <div class="rx-content"><strong>Visit outcome</strong> <?= clean($prescription['disposition']?:'Not specified') ?>
        <?php if(trim((string)$prescription['prescription'])!==''): ?><p><strong>Approved prescription</strong><br><?= nl2br(clean($prescription['prescription'])) ?></p><?php endif; ?>
        <?php if(trim((string)$prescription['tests_procedures'])!==''): ?><p><strong>Tests / Procedures</strong><br><?= nl2br(clean($prescription['tests_procedures'])) ?></p><?php endif; ?>
        <?php if(trim((string)$prescription['follow_up_instructions'])!==''): ?><p><strong>Follow-up</strong><br><?= nl2br(clean($prescription['follow_up_instructions'])) ?></p><?php endif; ?>
      </div>
    </section>
    <div class="approval">
      Electronically approved by <?= clean((string)($prescription['approver_name']?:'Doctor')) ?>
      <?php if($approvedAt!==''): ?> · <?= clean($approvedAt) ?><?php endif; ?>
    </div>
  </main>
</body>
</html>
