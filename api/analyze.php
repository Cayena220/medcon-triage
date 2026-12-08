<?php
require_once '../includes/config.php';
header('Content-Type: application/json');
if ($_SERVER['REQUEST_METHOD']!=='POST'){echo json_encode(['error'=>'POST only']);exit;}

$d = json_decode(file_get_contents('php://input'), true);
if (!is_array($d)){echo json_encode(['error'=>'Invalid JSON']);exit;}

if(empty($d['is_unidentified'])
    &&pregnancyComplaintNeedsSexReview($d['sex']??'',$d['primary_complaint']??'')
    &&empty($d['pregnancy_sex_reviewed'])){
    http_response_code(422);
    echo json_encode(['error'=>'Review the recorded sex and pregnancy-related complaint before continuing. This review reminder does not delay urgent or emergency care.']);
    exit;
}
$assessmentError = validateDecisionSupportAssessment($d);
if ($assessmentError) { echo json_encode(['error'=>$assessmentError]); exit; }
$vitalError = validateVitalSigns($d);
if ($vitalError) { echo json_encode(['error'=>$vitalError]); exit; }

$sys=(int)($d['bp_systolic']??0); $hr=(int)($d['heart_rate']??0);
$rr=(int)($d['respiratory_rate']??0); $tmp=(float)($d['temperature']??0);
$sp=(int)($d['spo2']??0);
$mewsSpo2=!empty($d['is_unidentified'])&&$sp===0?null:$sp;
$mews=calcMEWS($sys,$hr,$rr,$tmp,$mewsSpo2);
$mewsTotal=(int)$mews['total'];
$decisionSupport=classifyDecisionSupport($d,$mewsTotal,$d['dss_override']??null);
$category=$decisionSupport['category'];
$classification=$decisionSupport['classification'];

$responseText=$decisionSupport['response_minutes']===0
    ? 'immediate'
    : ($decisionSupport['response_minutes']===null?'nurse review required':'within '.$decisionSupport['response_minutes'].' minutes');
$recommendation=$category===null
    ? 'Assessment is incomplete. Nurse review and a documented final classification are required; do not assume low risk.'
    : 'Assessment recommended '.$responseText.'.';
$disposition=$category!==null&&$category<=2?'ER Referral':'OPD';
$department=[
    'department'=>$decisionSupport['department'],
    'category'=>detectSymptomCategory($d['primary_complaint']??'', $d['additional_notes']??''),
    'reason'=>$decisionSupport['department_reason']
];
echo json_encode([
  'classification'=>$classification,
  'decision_support'=>$decisionSupport,
  'confidence'=>$decisionSupport['requires_review']?0:100,
  'risk_signals'=>$decisionSupport['reasons'],
  'recommendation'=>$recommendation,
  'disposition'=>$disposition,
  'mews'=>$mews,
  'mews_total'=>$mewsTotal,
  'department'=>$department['department'],
  'symptom_category'=>$department['category'],
  'department_reason'=>$department['reason'],
  'recommended_dept'=>$department['department']
], JSON_UNESCAPED_UNICODE);
