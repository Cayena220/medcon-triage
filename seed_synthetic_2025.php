<?php
if(PHP_SAPI!=='cli'){
    http_response_code(403);
    exit("This synthetic-data seeder can only be run from the command line.\n");
}

if(!in_array('--seed-synthetic-2025',$argv,true)||!in_array('--confirm',$argv,true)){
    fwrite(STDERR,"Usage: php seed_synthetic_2025.php --seed-synthetic-2025 --confirm\n");
    exit(2);
}

require_once __DIR__.'/includes/config.php';
$probe=new mysqli(DB_HOST,DB_USER,DB_PASS,DB_NAME);
if($probe->connect_error)throw new RuntimeException('Unable to verify the configured database: '.$probe->connect_error);
$databaseResult=$probe->query('SELECT DATABASE() AS database_name');
if(!$databaseResult)throw new RuntimeException('Unable to verify the configured database: '.$probe->error);
$databaseName=(string)($databaseResult->fetch_assoc()['database_name']??'');
$probe->close();
if(!preg_match('/(?:_demo|_test)$/i',$databaseName)){
    fwrite(STDERR,"Refusing to seed: the configured database name must end in _demo or _test.\n");
    exit(1);
}
$db=db();

$marker='Synthetic reporting sample 2025';
$duplicateCheck=$db->prepare('SELECT COUNT(*) AS sample_count FROM triage_records WHERE primary_complaint=?');
if(!$duplicateCheck)throw new RuntimeException('Unable to check for existing synthetic samples: '.$db->error);
$duplicateCheck->bind_param('s',$marker);
if(!$duplicateCheck->execute())throw new RuntimeException('Unable to check for existing synthetic samples: '.$duplicateCheck->error);
$alreadySeeded=(int)($duplicateCheck->get_result()->fetch_assoc()['sample_count']??0);
$duplicateCheck->close();
if($alreadySeeded>0){
    fwrite(STDERR,"Synthetic 2025 reporting samples already exist; no records were inserted.\n");
    exit(1);
}

$departmentCounts=[
    'OPD'=>36,'ER'=>24,'OR'=>12,'IM'=>24,'GS'=>24,
    'PEDIA'=>48,'OB/GYN'=>24,'ORTHO'=>16,'ENT'=>16,'DR'=>16
];
$departments=[];
foreach($departmentCounts as $department=>$count){
    for($i=0;$i<$count;$i++)$departments[]=$department;
}
$patientStmt=$db->prepare("INSERT INTO patients
    (last_name,first_name,middle_name,date_of_birth,age,sex,address,is_returning)
    VALUES (?,?,?,?,?,?,?,0)");
$triageStmt=$db->prepare("INSERT INTO triage_records
    (patient_id,department,department_reason,ai_class,ai_confidence,dss_category,
     dss_recommended_category,disposition,status,primary_complaint,doctor_notes,created_at,updated_at)
    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)");
if(!$patientStmt||!$triageStmt)throw new RuntimeException('Unable to prepare synthetic reporting records: '.$db->error);
if(!$db->begin_transaction())throw new RuntimeException('Unable to begin synthetic data transaction: '.$db->error);

try{
    foreach($departments as $index=>$department){
        $number=$index+1;
        $firstName=sprintf('Synthetic 2025-%04d',$number);
        $lastName='Test Patient';
        $middleName='';
        $dateOfBirth=sprintf('%04d-%02d-%02d',1980+($index%30),1+($index%12),1+($index%27));
        $age=2025-(1980+($index%30));
        $sex=$index%2===0?'Female':'Male';
        $address='Synthetic test record';
        $patientStmt->bind_param('ssssiss',$lastName,$firstName,$middleName,$dateOfBirth,$age,$sex,$address);
        if(!$patientStmt->execute())throw new RuntimeException('Unable to insert synthetic patient: '.$patientStmt->error);
        $patientId=(int)$db->insert_id;

        $category=($index%10)<2?1:(($index%10)<4?3:(($index%10)<6?4:5));
        $classification=$category<=2?'EMERGENCY':($category<=4?'URGENT':'OPD');
        $disposition=$category<=2?'ER Referral':'OPD';
        $month=1+($index%12);
        $day=10+($index%15);
        $hour=($index*5)%24;
        $createdAt=sprintf('2025-%02d-%02d %02d:%02d:00',$month,$day,$hour,($index*7)%60);
        $departmentReason='Synthetic report sample for testing only.';
        $confidence=100;
        $status='Completed';
        $triageStmt->bind_param(
            'isssiiissssss',
            $patientId,$department,$departmentReason,$classification,$confidence,
            $category,$category,$disposition,$status,$marker,$departmentReason,$createdAt,$createdAt
        );
        if(!$triageStmt->execute())throw new RuntimeException('Unable to insert synthetic triage record: '.$triageStmt->error);
    }
    if(!$db->commit())throw new RuntimeException('Unable to commit synthetic report data: '.$db->error);
}catch(Throwable $error){
    $db->rollback();
    throw $error;
}finally{
    $patientStmt->close();
    $triageStmt->close();
}

fwrite(STDOUT,'Inserted '.count($departments).' synthetic 2025 reporting records into '.$databaseName.".\n");
