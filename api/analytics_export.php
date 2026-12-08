<?php
require_once '../includes/config.php';
require_once '../includes/csv_export.php';
requireAdmin();
$db=db();
require_once '../includes/admin_analytics_data.php';

$classificationSql="CASE
    WHEN tr.dss_category BETWEEN 1 AND 2 THEN 'Emergency'
    WHEN tr.dss_category BETWEEN 3 AND 4 THEN 'Urgent'
    WHEN tr.dss_category=5 THEN 'Non-Urgent'
    WHEN q.priority >= 4 THEN 'Emergency'
    WHEN q.priority BETWEEN 2 AND 3 THEN 'Urgent'
    WHEN UPPER(tr.ai_class)='EMERGENCY' THEN 'Emergency'
    WHEN UPPER(tr.ai_class)='URGENT' THEN 'Urgent'
    ELSE 'Non-Urgent' END";
$periodClassificationStmt=$db->prepare("SELECT ($classificationSql) AS classification_label,COUNT(*) AS total
    FROM triage_records tr LEFT JOIN queue q ON q.triage_id=tr.id
    WHERE tr.status<>'Draft' AND tr.created_at>=? AND tr.created_at<DATE_ADD(?,INTERVAL 1 DAY)
    GROUP BY classification_label");
if(!$periodClassificationStmt)die('Unable to prepare analytics classification export: '.clean($db->error));
$periodClassificationStmt->bind_param('ss',$start,$end);
if(!$periodClassificationStmt->execute())die('Unable to load analytics classification export: '.clean($periodClassificationStmt->error));
$periodClassificationCounts=['Emergency'=>0,'Urgent'=>0,'Non-Urgent'=>0];
$periodClassificationResult=$periodClassificationStmt->get_result();
while($row=$periodClassificationResult->fetch_assoc()){
    $periodClassificationCounts[$row['classification_label']]=(int)$row['total'];
}
$periodClassificationStmt->close();

$recordStmt=$db->prepare("SELECT tr.*,p.last_name,p.first_name,p.middle_name,p.date_of_birth,p.sex,
        COALESCE(NULLIF(pm.address,''),p.address) AS patient_address,
        pm.contact_number,pm.occupation,pm.hospital_mrn,pm.medical_history,pm.allergies,
        q.queue_number,q.queue_class,q.status AS q_status,
        nurse.full_name AS nurse_name,doctor.full_name AS doctor_name
    FROM triage_records tr
    JOIN patients p ON p.id=tr.patient_id
    LEFT JOIN patient_master pm ON pm.id=COALESCE(tr.patient_master_id,p.patient_master_id)
    LEFT JOIN queue q ON q.triage_id=tr.id
    LEFT JOIN users nurse ON nurse.id=tr.nurse_id
    LEFT JOIN users doctor ON doctor.id=tr.doctor_id
    WHERE tr.status<>'Draft' AND tr.created_at>=? AND tr.created_at<DATE_ADD(?,INTERVAL 1 DAY)
    ORDER BY tr.created_at DESC,tr.id DESC");
if(!$recordStmt)die('Unable to prepare analytics triage-record export: '.clean($db->error));
$recordStmt->bind_param('ss',$start,$end);
if(!$recordStmt->execute())die('Unable to load analytics triage-record export: '.clean($recordStmt->error));
$records=$recordStmt->get_result();

sendExcelCsvHeaders('MedCon_Analytics_Full_Report_'.$start.'_to_'.$end.'.csv');
$out=fopen('php://output','w');
if($out===false)die('Unable to open analytics CSV output stream.');
writeExcelCsvRow($out,['MedCon Analytics Full Report']);
writeExcelCsvRow($out,['Report range',$start.' to '.$end]);
writeExcelCsvRow($out,['Summary metric','Value']);
writeExcelCsvRow($out,['Non-draft triage records in selected range',$selectedPeriodTotal]);
writeExcelCsvRow($out,['All-time non-draft triage records',$allTimeTotal]);
writeExcelCsvRow($out,['Busiest arrival hour (all time)',$peakHourIndex===false?'':$hourLabels[$peakHourIndex]]);
writeExcelCsvRow($out,['Selected-period classification','Patient count']);
foreach($periodClassificationCounts as $label=>$total)writeExcelCsvRow($out,[$label,$total]);
writeExcelCsvRow($out,['All-time classification (as shown in Analytics)','Patient count']);
foreach($classificationCounts as $label=>$total)writeExcelCsvRow($out,[$label,$total]);
writeExcelCsvRow($out,['Daily triage volume (selected period)','Patient count']);
foreach($dateLabels as $index=>$label)writeExcelCsvRow($out,[$dateKeys[$index],$dailyCounts[$index]]);
writeExcelCsvRow($out,['Arrivals by hour (all time)','Patient count']);
foreach($hourLabels as $index=>$label)writeExcelCsvRow($out,[$label,$hourlyCounts[$index]]);
writeExcelCsvRow($out,[]);
writeExcelCsvRow($out,[
    'Triage ID','Record Date/Time','Patient Registry ID','Temporary Case ID','Last Name','First Name','Middle Name',
    'Date of Birth','Sex','Contact Number','Occupation','Address','Hospital MRN','Allergies',
    'Medical History','Returning Patient','Chief Complaint','Duration Value','Duration Unit','Additional Notes / History',
    'BP Systolic','BP Diastolic','Heart Rate','Respiratory Rate','Temperature C','SpO2 Percent','SpO2 Assessment','Weight Kg','Height Cm','BMI',
    'Onset Type','GCS Eye','GCS Verbal','GCS Motor','GCS Total','GCS Untestable Components',
    'MEWS BP Score','MEWS HR Score','MEWS RR Score','MEWS Temperature Score','MEWS SpO2 Score','MEWS Total',
    'Classification','DSS Recommended Classification','DSS Acuity','DSS Department','DSS Alert','DSS Priority Score',
    'AI Recommendation','Risk Signals','Nurse Confirmed','Nurse Override Note','Recommended Services','Disposition','Record Status',
    'Queue Number','Queue Status','Nurse Name','Doctor Name','Seen At','Completed At'
]);
while($r=$records->fetch_assoc()){
    $category=$r['dss_category']!==null?(int)$r['dss_category']:null;
    $classification=$category!==null?triageCategoryLabel($category):triageClassLabel($r['ai_class']);
    $emergency=$classification==='Emergency';
    $queueNumber=$emergency?'—':queueCode($r['queue_class'],$r['queue_number'],$category??$r['ai_class']);
    $status=$r['status']==='In Progress'?'In Consultation'
        :($r['status']==='Done'?'Completed':($r['status']==='Referred'&&$emergency?'Awaiting ER assessment':($r['status']==='Referred'?'Called':$r['status'])));
    $temporaryCase=!empty($r['temporary_case_id']);
    $oxygenAssessment=oxygenSaturationAssessment($temporaryCase&&(int)$r['spo2']===0?null:$r['spo2']);
    $mewsComplete=(int)$r['bp_systolic']>0&&(int)$r['heart_rate']>0&&(int)$r['respiratory_rate']>0
        &&(float)$r['temperature']>0&&(!$temporaryCase||(int)$r['spo2']>0);
    $createdAt=strtotime((string)$r['created_at']);
    $seenAt=!empty($r['seen_at'])?strtotime((string)$r['seen_at']):false;
    $doneAt=!empty($r['done_at'])?strtotime((string)$r['done_at']):false;
    writeExcelCsvRow($out,[
        $r['id'],$createdAt===false?'':date('Y-m-d H:i:s',$createdAt),$r['patient_master_id']??'',$r['temporary_case_id']??'',
        $r['last_name'],$r['first_name'],$r['middle_name']??'',$r['date_of_birth']??'',$r['sex']??'',$r['contact_number']??'',
        $r['occupation']??'',$r['patient_address']??'',$r['hospital_mrn']??'',
        $r['allergies']??'',$r['medical_history']??'',$r['is_returning']?'Yes':'No',$r['primary_complaint']??'',
        $r['duration_value']??'',$r['duration_unit']??'',$r['additional_notes']??'',$r['bp_systolic']??'',
        $r['bp_diastolic']??'',$r['heart_rate']??'',$r['respiratory_rate']??'',$r['temperature']??'',$r['spo2']??'',
        $oxygenAssessment['status'],
        $r['weight']??'',$r['height']??'',$r['bmi']??'',$r['onset_type']??'',
        $r['gcs_eye']??'',$r['gcs_verbal']??'',$r['gcs_motor']??'',$r['gcs_total']??'',$r['gcs_untestable']??'',
        $r['bp_systolic']?($r['mews_bp']??''):'',$r['heart_rate']?($r['mews_hr']??''):'',
        $r['respiratory_rate']?($r['mews_rr']??''):'',$r['temperature']?($r['mews_temp']??''):'',
        (!$temporaryCase||(int)$r['spo2']>0)?($r['mews_spo2']??''):'',
        $mewsComplete?($r['mews_total']??''):'Not calculated',
        $classification,$r['dss_recommended_category']!==null?triageCategoryLabel($r['dss_recommended_category']):'',
        $r['dss_acuity']??'',$r['dss_department']??'',formatCsvDecisionAlert($r['dss_alert']??''),$r['dss_priority_score']??'',
        $r['ai_recommendation']??'',formatCsvRiskSignals($r['ai_risk_signals']??''),$r['nurse_confirmed']?'Yes':'No',
        $r['nurse_override_comment']??'',$r['recommended_diagnostic_services']??'',$r['disposition']??'',$status,
        $queueNumber,$r['q_status']??'',$r['nurse_name']??'',$r['doctor_name']??'',
        $seenAt===false?'':date('Y-m-d H:i:s',$seenAt),$doneAt===false?'':date('Y-m-d H:i:s',$doneAt)
    ]);
}
$recordStmt->close();
fclose($out);
