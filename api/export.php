<?php
require_once '../includes/config.php';
require_once '../includes/history_filters.php';
requireNurse();
header('Content-Type: text/csv; charset=utf-8');
$historyFilters=patientHistoryFilters();
$historyOrder=patientHistoryOrder($historyFilters);
$today=date('Y-m-d');
$dateFrom=trim((string)($_GET['from']??$today));
$dateTo=trim((string)($_GET['to']??$today));
if($dateFrom==='all'||$dateTo==='all'){
    $dateFrom='';
    $dateTo='';
}elseif(isset($_GET['date'])&&!isset($_GET['from'])&&!isset($_GET['to'])){
    $legacyDate=trim((string)$_GET['date']);
    $dateFrom=$legacyDate==='today'?$today:$legacyDate;
    $dateTo=$dateFrom;
}
$calendarRange=patientHistoryDateRange($historyFilters);
if($calendarRange!==null)[$dateFrom,$dateTo]=$calendarRange;
$search=mb_substr(trim((string)($_GET['q']??'')),0,120);
$classification=(string)($_GET['class']??'');
$status=(string)($_GET['status']??'');
foreach([$dateFrom,$dateTo] as $dateValue){
if($dateValue!==''&&(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$dateValue)||!dobOk($dateValue))){
    http_response_code(400);
    exit('Enter a valid calendar date.');
}
}
if($dateFrom!==''&&$dateTo!==''&&$dateFrom>$dateTo){
    http_response_code(400);
    exit('The From date must be on or before the To date.');
}
if(!in_array($classification,['','EMERGENCY','URGENT','OPD'],true))$classification='';
if(!in_array($status,['','Draft','Waiting','Called','Awaiting ER assessment','In Consultation','Completed'],true))$status='';
$filename=$dateFrom!==''||$dateTo!==''
    ?'triage_'.($dateFrom?:'beginning').'_to_'.($dateTo?:'latest').'.csv'
    :'patient_log.csv';
header('Content-Disposition: attachment; filename="'.$filename.'"');
$db=db();
$classificationSql="CASE
    WHEN tr.dss_category BETWEEN 1 AND 2 THEN 'EMERGENCY'
    WHEN tr.dss_category BETWEEN 3 AND 4 THEN 'URGENT'
    WHEN tr.dss_category=5 THEN 'OPD'
    WHEN UPPER(tr.ai_class)='EMERGENCY' THEN 'EMERGENCY'
    WHEN UPPER(tr.ai_class)='URGENT' THEN 'URGENT'
    ELSE 'OPD' END";
$statusLabelSql="CASE tr.status
    WHEN 'In Progress' THEN 'In Consultation'
    WHEN 'Done' THEN 'Completed'
    WHEN 'Completed' THEN 'Completed'
    ELSE CASE WHEN ($classificationSql)='EMERGENCY'
        THEN 'Awaiting ER assessment'
        ELSE CASE WHEN tr.status='Referred' THEN 'Called' ELSE tr.status END
    END END";
$where=[];$params=[];$types='';
if($search!==''){
    $where[]="(CAST(tr.id AS CHAR) LIKE ? OR p.last_name LIKE ? OR p.first_name LIKE ? OR p.middle_name LIKE ? OR tr.primary_complaint LIKE ?)";
    $term='%'.$search.'%';
    array_push($params,$term,$term,$term,$term,$term);
    $types.='sssss';
}
if($historyFilters['temporary_id']!==''){$where[]='tr.temporary_case_id=?';$params[]=$historyFilters['temporary_id'];$types.='s';}
if($dateFrom!==''){$where[]='tr.created_at >= ?';$params[]=$dateFrom.' 00:00:00';$types.='s';}
if($dateTo!==''){$where[]='tr.created_at < DATE_ADD(?, INTERVAL 1 DAY)';$params[]=$dateTo;$types.='s';}
if($classification!==''){$where[]="($classificationSql)=?";$params[]=$classification;$types.='s';}
if($status!==''){$where[]="($statusLabelSql)=?";$params[]=$status;$types.='s';}
$whereSql=$where?'WHERE '.implode(' AND ',$where):'';
$sql="SELECT tr.*,p.last_name,p.first_name,p.middle_name,p.date_of_birth,p.sex,p.address AS patient_address,
        pm.address,pm.address_region,pm.address_province,pm.address_city,pm.address_barangay,pm.address_line,
        pm.contact_number,pm.occupation,pm.hospital_mrn,pm.medical_history,pm.allergies,
        u.full_name AS doctor_name,q.queue_number,q.queue_class,q.status AS q_status,q.added_at AS queue_added_at,q.called_at
    FROM triage_records tr
    JOIN patients p ON tr.patient_id=p.id
    LEFT JOIN patient_master pm ON pm.id=COALESCE(tr.patient_master_id,p.patient_master_id)
    LEFT JOIN users u ON u.id=tr.doctor_id
    LEFT JOIN queue q ON q.triage_id=tr.id
    $whereSql
    ORDER BY $historyOrder";
$stmt=$db->prepare($sql);
if(!$stmt){http_response_code(500);exit('Unable to prepare patient-log export: '.clean($db->error));}
if($types!=='')$stmt->bind_param($types,...$params);
if(!$stmt->execute()){http_response_code(500);exit('Unable to load patient-log export: '.clean($stmt->error));}
$rows=$stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();
$out=fopen('php://output','w');
fwrite($out,"\xEF\xBB\xBF");
fputcsv($out,[
    'Triage ID','Recorded Date/Time','Triage Submitted At','Temporary Case ID','Last Name','First Name','Middle Name','Date of Birth','Age','Sex',
    'Complete Address','Contact Number','Occupation','Hospital MRN','Medical History','Allergies',
    'Primary Complaint','Duration','Additional Notes','Systolic BP','Diastolic BP','Heart Rate','Respiratory Rate','Temperature °C','SpO2 %',
    'Weight kg','Height cm','BMI','GCS Eye','GCS Verbal','GCS Motor','GCS Total',
    'MEWS SBP Score','MEWS HR Score','MEWS RR Score','MEWS Temperature Score','MEWS SpO2 Score','MEWS Total',
    'DSS Final Classification','DSS Recommended Classification','DSS Acuity','DSS Department','DSS Alert','DSS Priority Score',
    'Nurse Override Reason','Nurse Confirmed','Doctor','Follow-up Instructions','Disposition','Triage Status',
    'Seen At','Completed At','Queue Number','Queue Status','Queue Added At','Queue Called At'
]);
function excelSafeCsvCell($value) {
    if(is_string($value)&&preg_match('/^[\x00-\x20]*[=+\-@]/',$value))return "'".$value;
    return $value;
}
foreach($rows as $r){
    $isEmergency=(strtoupper((string)$r['ai_class'])==='EMERGENCY')
        ||($r['dss_category']!==null&&(int)$r['dss_category']<=2);
    $queueCodeValue=$isEmergency?'—':queueCode($r['queue_class'],$r['queue_number'],$r['dss_category']??$r['ai_class']);
    $statusValue=$r['status']==='In Progress'?'In Consultation'
        :($r['status']==='Done'||$r['status']==='Completed'?'Completed'
        :($isEmergency?'Awaiting ER assessment':($r['status']==='Referred'?'Called':$r['status'])));
    $address=formatPatientAddress($r);
    if($address==='')$address=(string)($r['patient_address']??'');
    $duration=(int)($r['duration_value']??0)>0
        ?formatQuantityWithUnit($r['duration_value'],$r['duration_unit']??'')
        :'';
    $cells=[
        $r['id'],formatTriageRecordDateTime($r['created_at']??null),formatTriageRecordDateTime($r['triaged_at']??null),$r['temporary_case_id']??'',$r['last_name'],$r['first_name'],$r['middle_name']??'',
        $r['date_of_birth']??'',calculatePatientAge($r['date_of_birth']??null),$r['sex'],$address,$r['contact_number']??'',$r['occupation']??'',
        $r['hospital_mrn']??'',$r['medical_history']??'',$r['allergies']??'',
        $r['primary_complaint']??'',$duration,$r['additional_notes']??'',$r['bp_systolic'],$r['bp_diastolic'],$r['heart_rate'],
        $r['respiratory_rate'],$r['temperature'],$r['spo2'],$r['weight'],$r['height'],$r['bmi'],
        $r['gcs_eye']??'',$r['gcs_verbal']??'',$r['gcs_motor']??'',$r['gcs_total']??'',
        $r['mews_bp']??'',$r['mews_hr']??'',$r['mews_rr']??'',$r['mews_temp']??'',$r['mews_spo2']??'',$r['mews_total']??'',
        $r['dss_category']!==null?triageCategoryLabel($r['dss_category']):triageClassLabel($r['ai_class']),
        $r['dss_recommended_category']!==null?triageCategoryLabel($r['dss_recommended_category']):'',
        $r['dss_acuity']??'',$r['dss_department']??'',$r['dss_alert']??'',$r['dss_priority_score']??'',
        $r['nurse_override_comment']??'',$r['nurse_confirmed']??'',$r['doctor_name']??'',$r['follow_up_instructions']??'',
        $r['disposition']??'',$statusValue,$r['seen_at']??'',$r['done_at']??'',$queueCodeValue,$r['q_status']??'',
        $r['queue_added_at']??'',$r['called_at']??''
    ];
    fputcsv($out,array_map('excelSafeCsvCell',$cells));
}
fclose($out);
