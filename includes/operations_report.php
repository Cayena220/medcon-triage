<?php
function operationsReportTables(mysqli $db,string $start,string $end): array {
    $dates=[$start,$end];
    $range="created_at>=? AND created_at<DATE_ADD(?,INTERVAL 1 DAY)";
    $cases=$db->execute_query("SELECT COUNT(*) FROM triage_records WHERE status<>'Draft' AND $range",$dates)->fetch_row()[0];
    $completed=$db->execute_query("SELECT COUNT(*) FROM triage_records WHERE status IN ('Done','Completed')
        AND done_at>=? AND done_at<DATE_ADD(?,INTERVAL 1 DAY)",$dates)->fetch_row()[0];
    $tickets=$db->execute_query("SELECT COUNT(*) FROM queue WHERE queue_day BETWEEN ? AND ?",$dates)->fetch_row()[0];
    $referrals=$db->execute_query("SELECT COUNT(*) FROM triage_referrals WHERE referred_at>=? AND referred_at<DATE_ADD(?,INTERVAL 1 DAY)",$dates)->fetch_row()[0];
    $classification="CASE
        WHEN dss_category BETWEEN 1 AND 2 OR UPPER(ai_class)='EMERGENCY' THEN 'Emergency'
        WHEN dss_category BETWEEN 3 AND 4 OR UPPER(ai_class)='URGENT' THEN 'Urgent'
        ELSE 'Non-urgent' END";
    $sections=[
        'Overview'=>[['Measure','Value'],['Start date',$start],['End date',$end],['Triaged',(int)$cases],
            ['Completed visits',(int)$completed],['Queue tickets issued',(int)$tickets],['Referrals',(int)$referrals]],
    ];
    $queries=[
        'Triage'=>[['Date','Classification','Status','Cases'],"SELECT DATE(created_at),$classification AS acuity,status,COUNT(*)
            FROM triage_records WHERE status<>'Draft' AND $range GROUP BY DATE(created_at),acuity,status ORDER BY DATE(created_at),acuity,status"],
        'Departments'=>[['Department','Classification','Cases'],"SELECT COALESCE(NULLIF(TRIM(department),''),'Unassigned') AS dept,$classification AS acuity,COUNT(*)
            FROM triage_records WHERE status<>'Draft' AND $range GROUP BY dept,acuity ORDER BY dept,acuity"],
        'Peak Hours'=>[['Hour (Manila)','Arrivals'],"SELECT CONCAT(LPAD(HOUR(created_at),2,'0'),':00'),COUNT(*)
            FROM triage_records WHERE status<>'Draft' AND $range GROUP BY HOUR(created_at) ORDER BY HOUR(created_at)"],
        'Queue'=>[['Date','Queue','Current status','Tickets'],"SELECT queue_day,CASE queue_class WHEN 'U' THEN 'Urgent' WHEN 'N' THEN 'Non-urgent' ELSE 'Other' END,status,COUNT(*)
            FROM queue WHERE queue_day BETWEEN ? AND ? GROUP BY queue_day,queue_class,status ORDER BY queue_day,queue_class,status"],
        'Referrals'=>[['Date','From','To','Referrals'],"SELECT DATE(referred_at),from_department,to_department,COUNT(*)
            FROM triage_referrals WHERE referred_at>=? AND referred_at<DATE_ADD(?,INTERVAL 1 DAY)
            GROUP BY DATE(referred_at),from_department,to_department ORDER BY DATE(referred_at),from_department,to_department"],
    ];
    foreach($queries as $name=>[$headings,$query]){
        $sections[$name]=[$headings,...$db->execute_query($query,$dates)->fetch_all(MYSQLI_NUM)];
    }
    $sections['Users']=[['Role','Department','Current status','New accounts in period','Accounts created by period end'],
        ...$db->execute_query("SELECT role,COALESCE(NULLIF(TRIM(department),''),'—'),IF(is_active=1,'Active','Inactive'),
            SUM(created_at>=?),COUNT(*) FROM users WHERE created_at<DATE_ADD(?,INTERVAL 1 DAY)
            GROUP BY role,department,is_active ORDER BY role,department,is_active",$dates)->fetch_all(MYSQLI_NUM)];
    return $sections;
}
