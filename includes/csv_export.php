<?php
function sendExcelCsvHeaders($filename) {
    $safeFilename=preg_replace('/[^A-Za-z0-9._-]/','_',$filename);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="'.$safeFilename.'"');
    header('X-Content-Type-Options: nosniff');
    echo "\xEF\xBB\xBF";
}

function writeExcelCsvRow($stream,$values) {
    $safeValues=array_map(static function($value){
        if($value===null)return '';
        if(is_string($value)&&preg_match('/^[\x00-\x20]*[=+\-@]/',$value))return "'".$value;
        return $value;
    },$values);
    if(fputcsv($stream,$safeValues,',','"','')===false){
        throw new RuntimeException('Unable to write CSV export row.');
    }
}

function formatCsvRiskSignals($value) {
    if(!is_string($value)||trim($value)==='')return '';
    $decoded=json_decode($value,true);
    if(json_last_error()===JSON_ERROR_NONE&&is_array($decoded)){
        $signals=[];
        array_walk_recursive($decoded,static function($signal)use(&$signals){
            if(is_scalar($signal)&&trim((string)$signal)!=='')$signals[]=trim((string)$signal);
        });
        return implode('; ',$signals);
    }
    return trim(preg_replace('/\s+/u',' ',$value));
}

function formatCsvDecisionAlert($value) {
    $labels=[
        'ER NOW'=>'Immediate ER assessment',
        'PRIORITY_QUEUED'=>'Priority consultation',
        'NURSE_REVIEW'=>'Nurse review required',
        'NONE'=>'No alert'
    ];
    $key=strtoupper(trim((string)$value));
    return $labels[$key]??trim((string)$value);
}
