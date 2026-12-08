<?php
require_once __DIR__.'/../includes/config.php';

function expectSame($expected,$actual,$message) {
    if($expected!==$actual){
        throw new RuntimeException($message.' Expected '.var_export($expected,true).', got '.var_export($actual,true).'.');
    }
}

$validVitals=[
    'bp_systolic'=>'120',
    'bp_diastolic'=>'80',
    'heart_rate'=>'72',
    'respiratory_rate'=>'16',
    'temperature'=>'37.0',
    'spo2'=>'98'
];

expectSame(null,validateVitalSigns($validVitals),'Valid triage vitals should pass.');
expectSame('SpO₂ must be greater than 0% for a completed triage assessment.',validateVitalSigns(array_merge($validVitals,['spo2'=>'0'])),'Zero SpO2 must not pass as a completed reading.');
expectSame('SpO2 is out of valid range.',validateVitalSigns(array_merge($validVitals,['spo2'=>''])),'A missing SpO2 reading must not be coerced to zero.');
expectSame(null,validateVitalSigns(['spo2'=>'0'],false),'Unidentified emergency drafts may keep the existing zero-as-unrecorded marker.');

expectSame('Updated Account Name',triageNurseDisplayName(' Updated Account Name ','Original Saved Name'),'The current account name should remain the visible endorsement.');
expectSame('Original Saved Name',triageNurseDisplayName(' ','Original Saved Name'),'The saved endorsement name should remain as fallback.');
expectSame(true,pregnancyComplaintNeedsSexReview('Male','Possible pregnancy'),'Male plus a pregnancy complaint should require a demographic review.');
expectSame(true,pregnancyComplaintNeedsSexReview('Male','Prenatal care'),'Male plus prenatal care should require a demographic review.');
expectSame(false,pregnancyComplaintNeedsSexReview('Female','Pregnancy'),'Pregnancy complaints with Female recorded sex should not trigger a mismatch review.');
expectSame(false,pregnancyComplaintNeedsSexReview('Male','Headache'),'Unrelated complaints should not trigger a pregnancy mismatch review.');
expectSame(true,isOutpatientDepartment(' OPD '),'OPD department detection should ignore case and extra spaces.');
expectSame(false,isOutpatientDepartment('ER'),'Emergency Room doctors should retain Emergency Queue access.');
expectSame(true,isEmergencyDepartment(' er '),'ER department detection should ignore case and extra spaces.');
expectSame(false,isEmergencyDepartment('OPD'),'OPD should not be treated as the Emergency Room.');
expectSame('Cardiology',hospitalDepartmentName('Cardiology'),'Custom department names should display as entered.');
$departmentConnection=new class {
    public function query($sql) {
        $rows=[
            ['department_name'=>'Cardiology','department_code'=>null,'is_builtin'=>0,'is_active'=>1],
            ['department_name'=>'Archive','department_code'=>null,'is_builtin'=>0,'is_active'=>0],
            ['department_name'=>'ER','department_code'=>'ER','is_builtin'=>1,'is_active'=>1],
            ['department_name'=>'OR','department_code'=>'OR','is_builtin'=>1,'is_active'=>0]
        ];
        return new class($rows) {
            private $rows;
            public function __construct($rows){$this->rows=$rows;}
            public function fetch_assoc(){return array_shift($this->rows)?:null;}
            public function free(){}
        };
    }
};
$activeDepartments=hospitalDepartments($departmentConnection);
expectSame(true,in_array('Cardiology',$activeDepartments,true),'New active departments should be offered dynamically.');
expectSame(false,in_array('Archive',$activeDepartments,true),'Inactive departments should not be offered for new assignments.');
expectSame(false,in_array('OR',$activeDepartments,true),'Inactive built-in departments should not be offered for new assignments.');
expectSame(true,in_array('ER',$activeDepartments,true),'Active built-in departments should remain available for assignments.');
$allDepartments=hospitalDepartments($departmentConnection,true);
expectSame(true,in_array('Archive',$allDepartments,true),'Inactive departments should remain available for existing staff history.');
expectSame(true,in_array('OR',$allDepartments,true),'Inactive built-in departments should remain visible in department management.');
expectSame('Hermie, Canilao',formatPatientName('  HERMIE,   canilao  '),'Patient names should use title case and normalized spacing.');
expectSame("O'Neil",formatPatientName("o'neil"),'Names should capitalize letters after apostrophes.');
expectSame('Ana-Maria',formatPatientName('ana-maria'),'Hyphenated names should capitalize each part.');
expectSame(true,patientProfileIdentityMatches(
    ['last_name'=>'canilao','first_name'=>'hermie','middle_name'=>'','date_of_birth'=>'2000-01-02','sex'=>'Female'],
    'Canilao','Hermie','','2000-01-02','Female'
),'Name formatting must not change duplicate-profile identity matching.');

expectSame(0,calcMEWS(120,60,12,36.5,95)['total'],'Normal MEWS readings must remain zero.');
expectSame(3,calcMEWS(70,60,12,36.5,95)['bp'],'MEWS systolic boundary must remain unchanged.');
expectSame(2,calcMEWS(120,40,12,36.5,95)['hr'],'MEWS heart-rate boundary must remain unchanged.');
expectSame(2,calcMEWS(120,60,11,36.5,95)['rr'],'MEWS respiratory-rate boundary must remain unchanged.');
expectSame(2,calcMEWS(120,60,12,35.0,95)['temp'],'MEWS temperature boundary must remain unchanged.');
expectSame(3,calcMEWS(120,60,12,36.5,84)['spo2'],'MEWS oxygen boundary must remain unchanged.');

foreach ([
    ['heart_rate',40,'Bradycardia'], ['heart_rate',60,'Normal'], ['heart_rate',100,'Normal'], ['heart_rate',101,'Tachycardia'],
    ['temperature',27.9,'Severe Hypothermia'], ['temperature',28,'Moderate Hypothermia'],
    ['temperature',32,'Mild Hypothermia'], ['temperature',34,'Mild Hypothermia'],
    ['temperature',36.5,'Normal'], ['temperature',37.5,'Normal'], ['temperature',38,'Fever / Hyperthermia'],
    ['spo2',89,'Low Blood Oxygen'], ['spo2',90,'Below Normal'], ['spo2',94,'Below Normal'], ['spo2',95,'Normal'],
    ['respiratory_rate',11,'Bradypnea'], ['respiratory_rate',12,'Normal'], ['respiratory_rate',20,'Normal'], ['respiratory_rate',21,'Tachypnea'],
] as [$vital,$reading,$label]) {
    expectSame($label,vitalSignAssessment($vital,$reading)['label'],"Vital sign label for $vital at $reading.");
}
foreach ([
    [120,80,'Normal'], [120,79,'Elevated'], [130,79,'Stage 1 Hypertension'], [140,90,'Stage 2 Hypertension'],
    [180,89,'Stage 2 Hypertension'], [181,89,'Severe Hypertension'],
    [90,60,'Low'], [85,55,'Stage 1 Hypotension (Mild)'], [80,50,'Stage 2 Hypotension (Moderate)'],
    [70,40,'Stage 3 Hypotension (Severe)'],
] as [$systolic,$diastolic,$label]) {
    expectSame($label,bloodPressureAssessment($systolic,$diastolic)['label'],"Blood pressure label for $systolic/$diastolic.");
}
expectSame('mn',mewsScoreClass(0),'A zero MEWS total should use the green color class.');
expectSame('mn',mewsScoreClass(2),'MEWS totals from zero to two should use the green color class.');
expectSame('my',mewsScoreClass(3),'MEWS totals from three to four should use the yellow color class.');
expectSame('my',mewsScoreClass(4),'MEWS totals from three to four should use the yellow color class.');
expectSame('mu',mewsScoreClass(5),'MEWS totals from five to six should use the orange color class.');
expectSame('mu',mewsScoreClass(6),'MEWS totals from five to six should use the orange color class.');
expectSame('me',mewsScoreClass(7),'MEWS totals of seven or more should use the red color class.');
expectSame('Low Risk',mewsRiskLabel(2),'MEWS totals from zero to two should be labeled Low Risk.');
expectSame('Medium Risk',mewsRiskLabel(3),'MEWS totals from three to four should be labeled Medium Risk.');
expectSame('High Risk',mewsRiskLabel(5),'MEWS totals from five to six should be labeled High Risk.');
expectSame('Very High Risk',mewsRiskLabel(7),'MEWS totals of seven or more should be labeled Very High Risk.');

echo "Workflow regression checks passed.\n";
