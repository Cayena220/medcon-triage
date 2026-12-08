<?php
require_once '../includes/config.php';
header('Content-Type: application/json');
if ($_SERVER['REQUEST_METHOD']!=='POST') {
    http_response_code(405);
    echo json_encode(['error'=>'POST only']);
    exit;
}
requireNurse();

$d=json_decode(file_get_contents('php://input'),true);
if(!is_array($d)){
    http_response_code(400);
    echo json_encode(['error'=>'Invalid JSON']);
    exit;
}
if(!empty($d['is_unidentified'])){
    http_response_code(400);
    echo json_encode(['error'=>'Unidentified emergency cases do not create a Patient Registry profile.']);
    exit;
}

$last=formatPatientName((string)($d['last_name']??''));
$first=formatPatientName((string)($d['first_name']??''));
$middle=formatPatientName((string)($d['middle_name']??''));
$dob=trim((string)($d['date_of_birth']??''));
$sex=trim((string)($d['sex']??''));
$address=trim((string)($d['address']??''));
$contact=trim((string)($d['contact_number']??''));
$occupation=trim((string)($d['occupation']??''));
$addressRegion=trim((string)($d['address_region']??''));
$addressProvince=trim((string)($d['address_province']??''));
$addressCity=trim((string)($d['address_city']??''));
$addressBarangay=trim((string)($d['address_barangay']??''));
$addressLine=trim((string)($d['address_line']??''));
$profileIdInput=trim((string)($d['patient_master_id']??''));

if($last===''||$first===''){
    http_response_code(400);
    echo json_encode(['error'=>'Last name and first name are required to save a patient profile.']);
    exit;
}
if(mb_strlen($last)>100||mb_strlen($first)>100||mb_strlen($middle)>100){
    http_response_code(400);
    echo json_encode(['error'=>'Patient names must be 100 characters or fewer.']);
    exit;
}
if($dob===''||!dobOk($dob)){
    http_response_code(400);
    echo json_encode(['error'=>'Enter a valid date of birth before saving the patient profile.']);
    exit;
}
if(!in_array($sex,['Male','Female'],true)){
    http_response_code(400);
    echo json_encode(['error'=>'Select a valid sex before saving the patient profile.']);
    exit;
}
if(strlen($contact)>30){
    http_response_code(400);
    echo json_encode(['error'=>'Contact number must be 30 characters or fewer.']);
    exit;
}
if(mb_strlen($occupation)>100){
    http_response_code(400);
    echo json_encode(['error'=>'Occupation must be 100 characters or fewer.']);
    exit;
}
if(mb_strlen($addressRegion)>100||mb_strlen($addressProvince)>100||mb_strlen($addressCity)>100||mb_strlen($addressBarangay)>100||mb_strlen($addressLine)>255){
    http_response_code(400);
    echo json_encode(['error'=>'Address fields are too long.']);
    exit;
}
if($profileIdInput!==''&&!ctype_digit($profileIdInput)){
    http_response_code(400);
    echo json_encode(['error'=>'Invalid Patient Registry profile ID.']);
    exit;
}

$age=calculatePatientAge($dob);
if($age===null){
    http_response_code(400);
    echo json_encode(['error'=>'Unable to calculate age from the supplied Date of Birth.']);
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
if(!$db->begin_transaction()){
    http_response_code(500);
    echo json_encode(['error'=>'Unable to start Patient Registry save: '.$db->error]);
    exit;
}

$profileId=(int)$profileIdInput;
$isReturning=!empty($d['patient_registry_is_returning']);
$created=false;
if($profileId===0){
    try{
        $possibleProfiles=findPotentialPatientProfiles($db,$last,$first,$dob,0,$middle,$sex);
    }catch(RuntimeException $e){
        $db->rollback();
        http_response_code(500);
        echo json_encode(['error'=>$e->getMessage()]);
        exit;
    }
    $identityMatches=array_values(array_filter($possibleProfiles,static function($profile)use($last,$first,$middle,$dob,$sex){
        return patientProfileIdentityMatches($profile,$last,$first,$middle,$dob,$sex);
    }));
    if(count($identityMatches)===1){
        $profileId=(int)$identityMatches[0]['id'];
        $isReturning=true;
    }elseif(count($identityMatches)>1){
        $db->rollback();
        http_response_code(409);
        echo json_encode([
            'error'=>'More than one existing profile matches this patient. Select the correct profile in Returning Patient Lookup.',
            'requires_profile_selection'=>true
        ]);
        exit;
    }elseif($possibleProfiles&&empty($d['confirm_possible_duplicate'])){
        $db->rollback();
        http_response_code(409);
        echo json_encode([
            'error'=>'One or more profiles have the same first and last name. Review their dates of birth and other details before continuing.',
            'requires_duplicate_confirmation'=>true,
            'possible_duplicates'=>array_map(static function($profile){
                return [
                    'id'=>(int)$profile['id'],
                    'last_name'=>$profile['last_name'],
                    'first_name'=>$profile['first_name'],
                    'middle_name'=>$profile['middle_name'],
                    'date_of_birth'=>$profile['date_of_birth'],
                    'sex'=>$profile['sex']
                ];
            },$possibleProfiles)
        ]);
        exit;
    }
}
if($profileId>0){
    $check=$db->prepare('SELECT id,last_name,first_name,middle_name,date_of_birth,sex FROM patient_master WHERE id=? LIMIT 1 FOR UPDATE');
    if(!$check){
        $db->rollback();
        http_response_code(500);
        echo json_encode(['error'=>'Unable to verify Patient Registry profile: '.$db->error]);
        exit;
    }
    $check->bind_param('i',$profileId);
    if(!$check->execute()){
        $error=$check->error;
        $check->close();
        $db->rollback();
        http_response_code(500);
        echo json_encode(['error'=>'Unable to verify Patient Registry profile: '.$error]);
        exit;
    }
    $existing=$check->get_result()->fetch_assoc();
    $check->close();
    if(!$existing){
        $db->rollback();
        http_response_code(404);
        echo json_encode(['error'=>'The selected Patient Registry profile no longer exists. Search for the patient again.']);
        exit;
    }
    if(!patientProfileIdentityMatches($existing,$last,$first,$middle,$dob,$sex)){
        $db->rollback();
        http_response_code(409);
        echo json_encode(['error'=>'The selected profile does not match the entered name and birth date. Search again or update the profile in Patient Registry first.']);
        exit;
    }
}

if($profileId>0){
    $save=$db->prepare('UPDATE patient_master SET last_name=?,first_name=?,middle_name=?,date_of_birth=?,age=?,sex=?,address=?,address_region=?,address_province=?,address_city=?,address_barangay=?,address_line=?,contact_number=?,occupation=? WHERE id=?');
    if(!$save){
        $db->rollback();
        http_response_code(500);
        echo json_encode(['error'=>'Unable to prepare Patient Registry profile update: '.$db->error]);
        exit;
    }
    $save->bind_param('ssssisssssssssi',$last,$first,$middle,$dob,$age,$sex,$address,$addressRegion,$addressProvince,$addressCity,$addressBarangay,$addressLine,$contact,$occupation,$profileId);
}else{
    $save=$db->prepare('INSERT INTO patient_master (last_name,first_name,middle_name,date_of_birth,age,sex,address,address_region,address_province,address_city,address_barangay,address_line,contact_number,occupation) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    if(!$save){
        $db->rollback();
        http_response_code(500);
        echo json_encode(['error'=>'Unable to prepare Patient Registry profile: '.$db->error]);
        exit;
    }
    $save->bind_param('ssssisssssssss',$last,$first,$middle,$dob,$age,$sex,$address,$addressRegion,$addressProvince,$addressCity,$addressBarangay,$addressLine,$contact,$occupation);
    $created=true;
}
if(!$save->execute()){
    $error=$save->error;
    $save->close();
    $db->rollback();
    http_response_code(500);
    echo json_encode(['error'=>'Unable to save Patient Registry profile: '.$error]);
    exit;
}
if($created)$profileId=(int)$db->insert_id;
$save->close();
if(!$db->commit()){
    $error=$db->error;
    $db->rollback();
    http_response_code(500);
    echo json_encode(['error'=>'Unable to complete Patient Registry save: '.$error]);
    exit;
}

writeAuditLog(
    $db,
    $created?'patient_registry_created':'patient_registry_updated',
    'patient_master',
    $profileId,
    'Patient profile saved from triage intake'
);
echo json_encode([
    'success'=>true,
    'patient_master_id'=>$profileId,
    'is_returning'=>$isReturning
]);
