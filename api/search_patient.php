<?php
require_once '../includes/config.php';
header('Content-Type: application/json');
if ($_SERVER['REQUEST_METHOD']!=='POST'){echo json_encode(['error'=>'POST only']);exit;}
requireNurse();

$d=json_decode(file_get_contents('php://input'),true)?:[];
$q = trim($d['query'] ?? '');
$defaultLimit=$q===''?5:50;
$limit = (int)($d['limit'] ?? $defaultLimit);
if ($limit < 1) $limit = $defaultLimit;
if ($limit > 50) $limit = 50;

$db=db();
try {
    ensurePatientOccupationColumn($db);
} catch (RuntimeException $e) {
    http_response_code(500);
    echo json_encode(['ok'=>false,'error'=>$e->getMessage()]);
    exit;
}
$rows=[];

if ($q !== '') {
    $terms = preg_split('/\s+/', mb_substr($q,0,120), -1, PREG_SPLIT_NO_EMPTY);
    $conditions=[];$params=[];$types='';
    foreach($terms as $term){
        $conditions[]="(last_name LIKE ? OR first_name LIKE ? OR middle_name LIKE ? OR hospital_mrn LIKE ?)";
        $like='%'.$term.'%';
        array_push($params,$like,$like,$like,$like);
        $types.='ssss';
    }
    $where=implode(' AND ',$conditions);
    $stmt = $db->prepare("SELECT pm.id,pm.last_name,pm.first_name,pm.middle_name,pm.date_of_birth,pm.age,pm.sex,
        COALESCE(NULLIF(TRIM(pm.address),''),(SELECT NULLIF(TRIM(legacy_patient.address),'')
            FROM patients legacy_patient
            WHERE legacy_patient.patient_master_id=pm.id
              AND legacy_patient.address IS NOT NULL AND TRIM(legacy_patient.address)<>''
            ORDER BY legacy_patient.created_at DESC,legacy_patient.id DESC LIMIT 1)) AS address,
        pm.address_region,pm.address_province,pm.address_city,pm.address_barangay,pm.address_line,pm.contact_number,pm.occupation,
        pm.hospital_mrn,pm.medical_history,pm.allergies,
        (SELECT COUNT(*) FROM triage_records tr LEFT JOIN patients linked_patient ON linked_patient.id=tr.patient_id
            WHERE tr.patient_master_id=pm.id OR linked_patient.patient_master_id=pm.id) AS visit_count,
        (SELECT MAX(tr.created_at) FROM triage_records tr LEFT JOIN patients linked_patient ON linked_patient.id=tr.patient_id
            WHERE tr.patient_master_id=pm.id OR linked_patient.patient_master_id=pm.id) AS last_visit,
        (SELECT COALESCE(tr.done_at,tr.seen_at) FROM triage_records tr LEFT JOIN patients linked_patient ON linked_patient.id=tr.patient_id
            WHERE (tr.patient_master_id=pm.id OR linked_patient.patient_master_id=pm.id)
              AND (tr.done_at IS NOT NULL OR tr.seen_at IS NOT NULL)
            ORDER BY COALESCE(tr.done_at,tr.seen_at) DESC,tr.id DESC LIMIT 1) AS last_consultation_at
        FROM patient_master pm WHERE $where ORDER BY last_visit IS NULL, last_visit DESC LIMIT ?");
    if(!$stmt){
        http_response_code(500);
        echo json_encode(['ok'=>false,'error'=>'Unable to prepare patient search: '.$db->error]);
        exit;
    }
    $params[]=$limit;$types.='i';
    $stmt->bind_param($types,...$params);
    if(!$stmt->execute()){
        $error=$stmt->error;$stmt->close();
        http_response_code(500);
        echo json_encode(['ok'=>false,'error'=>'Unable to search the patient registry: '.$error]);
        exit;
    }
    $res=$stmt->get_result();
    $rows=$res->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
} else {
    $res = $db->query("SELECT pm.id,pm.last_name,pm.first_name,pm.middle_name,pm.date_of_birth,pm.age,pm.sex,
        COALESCE(NULLIF(TRIM(pm.address),''),(SELECT NULLIF(TRIM(legacy_patient.address),'')
            FROM patients legacy_patient
            WHERE legacy_patient.patient_master_id=pm.id
              AND legacy_patient.address IS NOT NULL AND TRIM(legacy_patient.address)<>''
            ORDER BY legacy_patient.created_at DESC,legacy_patient.id DESC LIMIT 1)) AS address,
        pm.address_region,pm.address_province,pm.address_city,pm.address_barangay,pm.address_line,pm.contact_number,pm.occupation,
        pm.hospital_mrn,pm.medical_history,pm.allergies,
        (SELECT COUNT(*) FROM triage_records tr LEFT JOIN patients linked_patient ON linked_patient.id=tr.patient_id
            WHERE tr.patient_master_id=pm.id OR linked_patient.patient_master_id=pm.id) AS visit_count,
        (SELECT MAX(tr.created_at) FROM triage_records tr LEFT JOIN patients linked_patient ON linked_patient.id=tr.patient_id
            WHERE tr.patient_master_id=pm.id OR linked_patient.patient_master_id=pm.id) AS last_visit,
        (SELECT COALESCE(tr.done_at,tr.seen_at) FROM triage_records tr LEFT JOIN patients linked_patient ON linked_patient.id=tr.patient_id
            WHERE (tr.patient_master_id=pm.id OR linked_patient.patient_master_id=pm.id)
              AND (tr.done_at IS NOT NULL OR tr.seen_at IS NOT NULL)
            ORDER BY COALESCE(tr.done_at,tr.seen_at) DESC,tr.id DESC LIMIT 1) AS last_consultation_at
        FROM patient_master pm ORDER BY last_visit IS NULL, last_visit DESC LIMIT $limit");
    if(!$res){
        http_response_code(500);
        echo json_encode(['ok'=>false,'error'=>'Unable to load recent patient profiles: '.$db->error]);
        exit;
    }
    $rows=$res->fetch_all(MYSQLI_ASSOC);
}

foreach($rows as &$row){
    $row['last_name']=formatPatientName((string)($row['last_name']??''));
    $row['first_name']=formatPatientName((string)($row['first_name']??''));
    $row['middle_name']=formatPatientName((string)($row['middle_name']??''));
    $row['age']=calculatePatientAge($row['date_of_birth']??null);
    $row['address']=formatPatientAddress($row);
}
unset($row);

echo json_encode(['ok'=>true, 'results'=>$rows]);
