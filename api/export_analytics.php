<?php
require_once '../includes/config.php';
require_once '../includes/csv_export.php';
require_once '../includes/operations_report.php';
requireReportsAccess();
$db=db();
ensureTriageReferralSchema($db);
$monthly=($_GET['format']??'')==='xlsx';
if($monthly){
    $month=$_GET['month']??date('Y-m');
    if(!is_string($month)||!preg_match('/^(20[0-9]{2})-(0[1-9]|1[0-2])$/D',$month)){
        http_response_code(400);exit('Choose a valid workbook month.');
    }
    $start=$month.'-01';
    $end=(new DateTimeImmutable($start))->format('Y-m-t');
    require_once '../includes/xlsx_export.php';
    sendOperationsWorkbook(operationsReportTables($db,$start,$end),'medcon-operations-'.$month.'.xlsx');
    exit;
}
require_once '../includes/admin_analytics_data.php';
$sections=operationsReportTables($db,$start,$end);
sendExcelCsvHeaders('medcon-operations-'.$start.'-to-'.$end.'.csv');
$out=fopen('php://output','w');
writeExcelCsvRow($out,['Section','Period start','Period end','Date or time','Group','Classification or destination','Status','Count','Value','Accounts by period end']);
foreach($sections as $section=>$rows){
    foreach(array_slice($rows,1) as $row){
        $detail=match($section){
            'Overview'=>['',$row[0],'','',is_int($row[1])?$row[1]:'',is_int($row[1])?'':$row[1],''],
            'Triage'=>[$row[0],'',$row[1],$row[2],$row[3],'',''],
            'Departments'=>['',$row[0],$row[1],'',$row[2],'',''],
            'Peak Hours'=>[$row[0],'','','',$row[1],'',''],
            'Queue'=>[$row[0],$row[1],'',$row[2],$row[3],'',''],
            'Referrals'=>[$row[0],$row[1],$row[2],'',$row[3],'',''],
            'Users'=>['',$row[0],$row[1],$row[2],$row[3],'',$row[4]],
        };
        writeExcelCsvRow($out,[$section,$start,$end,...$detail]);
    }
}
fclose($out);
