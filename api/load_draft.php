<?php
require_once '../includes/config.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');
requireNurse();

$draftIdValue=$_GET['id']??'';
$draftId=is_string($draftIdValue)&&ctype_digit($draftIdValue)?(int)$draftIdValue:0;
if($draftId<1){
    http_response_code(400);
    echo json_encode(['error'=>'A valid draft ID is required.']);
    exit;
}

$db=db();
try{
    ensurePatientOccupationColumn($db);
}catch(RuntimeException $e){
    http_response_code(500);
    echo json_encode(['error'=>$e->getMessage()]);
    exit;
}
$stmt=$db->prepare("SELECT tr.id AS draft_id,tr.patient_id,tr.patient_master_id,tr.is_returning,
        tr.temporary_case_id,tr.is_unidentified,tr.bp_systolic,tr.bp_diastolic,tr.heart_rate,
        tr.respiratory_rate,tr.temperature,tr.spo2,tr.weight,tr.height,tr.primary_complaint,
        tr.duration_value,tr.duration_unit,tr.additional_notes,
        tr.onset_type,tr.gcs_eye,tr.gcs_verbal,tr.gcs_motor,tr.gcs_untestable,tr.pwd,
        p.last_name,p.first_name,p.middle_name,
        COALESCE(p.date_of_birth,pm.date_of_birth) AS date_of_birth,
        p.age,p.sex,COALESCE(NULLIF(pm.address,''),p.address) AS address,
        pm.address_region,pm.address_province,pm.address_city,pm.address_barangay,pm.address_line,
        COALESCE(NULLIF(pm.contact_number,''),'') AS contact_number,
        COALESCE(NULLIF(pm.occupation,''),'') AS occupation
    FROM triage_records tr
    JOIN patients p ON p.id=tr.patient_id
    LEFT JOIN patient_master pm ON pm.id=COALESCE(tr.patient_master_id,p.patient_master_id)
    WHERE tr.id=? AND tr.status='Draft'
    LIMIT 1");
if(!$stmt){
    http_response_code(500);
    echo json_encode(['error'=>'Unable to prepare draft lookup: '.$db->error]);
    exit;
}
$stmt->bind_param('i',$draftId);
if(!$stmt->execute()){
    $error=$stmt->error;
    $stmt->close();
    http_response_code(500);
    echo json_encode(['error'=>'Unable to load the saved draft: '.$error]);
    exit;
}
$draft=$stmt->get_result()->fetch_assoc();
$stmt->close();
if(!$draft){
    http_response_code(404);
    echo json_encode(['error'=>'This draft is no longer available. It may already have been submitted.']);
    exit;
}

echo json_encode(['success'=>true,'draft'=>$draft]);
