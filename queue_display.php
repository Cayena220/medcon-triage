<?php
// Public Queue Display - No login required
// For TV/Monitor display in waiting area
require_once 'includes/config.php';
if(loggedIn()){
    requireLogin();
    if(isChiefOfHospital()){
        http_response_code(403);
        exit('Chief of Hospital access is limited to reports.');
    }
}
$db = db();
$doctorDisplayScope=isDoctor()?'AND '.doctorTriageScopeSql((int)$_SESSION['uid']):'';

// Get current queue status
$current = $db->query("SELECT q.queue_number,q.queue_class,q.priority,tr.ai_class,tr.disposition
    FROM queue q 
    JOIN triage_records tr ON q.triage_id = tr.id 
    WHERE q.status IN ('Called','In Consultation') AND q.queue_class IN ('U','N')
        AND (tr.dss_category IS NULL OR tr.dss_category NOT BETWEEN 1 AND 2)
        AND UPPER(COALESCE(tr.ai_class,''))<>'EMERGENCY'
        $doctorDisplayScope
    ORDER BY q.called_at DESC 
    LIMIT 1");
$nowServing = ($current && $current->num_rows > 0) ? $current->fetch_assoc() : null;

// Display the existing triage-priority queue order.
$allPatientsResult = $db->query("SELECT q.queue_number,q.queue_class,q.priority,tr.ai_class,tr.disposition,tr.mews_total
    FROM queue q 
    JOIN triage_records tr ON q.triage_id = tr.id 
    WHERE q.status='Waiting' AND q.queue_class IN ('U','N')
        AND (tr.dss_category IS NULL OR tr.dss_category NOT BETWEEN 1 AND 2)
        AND UPPER(COALESCE(tr.ai_class,''))<>'EMERGENCY'
        $doctorDisplayScope
    ORDER BY CASE q.queue_class WHEN 'U' THEN 0 ELSE 1 END,q.added_at ASC,tr.id ASC
    LIMIT 20");
$allPatients = ($allPatientsResult && $allPatientsResult->num_rows > 0) ? $allPatientsResult->fetch_all(MYSQLI_ASSOC) : [];

$emergencyCount = (int)($db->query("SELECT COUNT(*) c FROM triage_records tr
    WHERE tr.status IN ('Referred','Waiting','Called','In Progress','In Consultation')
        AND tr.ai_class='EMERGENCY' $doctorDisplayScope")->fetch_assoc()['c'] ?? 0);
$urgentPatients = array_values(array_filter($allPatients,static function($patient){return $patient['queue_class']==='U';}));
$nonUrgentPatients = array_values(array_filter($allPatients,static function($patient){return $patient['queue_class']==='N';}));
$urgentCount = count($urgentPatients);
$opdCount = count($nonUrgentPatients);
$waitingCount = $urgentCount + $opdCount;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta http-equiv="refresh" content="10">
<title>MedCon</title>
<link rel="icon" type="image/jpeg" href="assets/medcon-logo.jpg?v=<?= filemtime(__DIR__.'/assets/medcon-logo.jpg') ?>">
<link rel="stylesheet" href="css/fonts.css?v=<?= filemtime(__DIR__.'/css/fonts.css') ?>">
<style>
* { margin: 0; padding: 0; box-sizing: border-box; }
body {
    font-family: Inter, "Segoe UI", Roboto, Arial, sans-serif;
    background: #0f172a;
    color: #f1f5f9;
    min-height: 100vh;
    display: flex;
    flex-direction: column;
}
.header {
    background: #1e293b;
    padding: 30px 40px;
    border-bottom: 3px solid #334155;
    display: flex;
    justify-content: space-between;
    align-items: center;
}
.header h1 {
    font-size: 42px;
    font-weight: 800;
}
.header-brand {
    display: flex;
    align-items: center;
    gap: 20px;
    min-width: 0;
}
.header-brand img {
    width: 88px;
    height: 88px;
    object-fit: contain;
    border-radius: 14px;
    flex: none;
}
.header .time {
    font-size: 32px;
    font-weight: 600;
    color: #94a3b8;
}
.main {
    flex: 1;
    padding: 40px;
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 24px;
}
.now-serving {
    background: #1e293b;
    border-radius: 20px;
    padding: 50px;
    text-align: center;
    border: 4px solid #22c55e;
    display: flex;
    flex-direction: column;
    justify-content: center;
}
.now-serving h2 {
    font-size: 28px;
    color: #94a3b8;
    margin-bottom: 30px;
    text-transform: uppercase;
    letter-spacing: 2px;
}
.now-serving .number {
    font-size: 120px;
    font-weight: 800;
    color: #22c55e;
    line-height: 1;
}
.now-serving .name {
    font-size: 36px;
    margin-top: 20px;
    color: #f1f5f9;
}
.now-serving .priority {
    font-size: 24px;
    margin-top: 15px;
    padding: 10px 30px;
    border-radius: 30px;
    display: inline-block;
    align-self: center;
}
.priority-emergency {
    background: rgba(239, 68, 68, 0.2);
    color: #ef4444;
    border: 2px solid #ef4444;
}
.priority-nonurgent {
    background: rgba(34, 197, 94, 0.2);
    color: #22c55e;
    border: 2px solid #22c55e;
}
.next-queue {
    background: #1e293b;
    border-radius: 20px;
    padding: 40px;
    border: 2px solid #334155;
}
.next-queue h2 {
    font-size: 28px;
    color: #94a3b8;
    margin-bottom: 30px;
    text-transform: uppercase;
    letter-spacing: 2px;
}
.queue-list {
    display: flex;
    flex-direction: column;
    gap: 15px;
}
.queue-item {
    display: flex;
    align-items: center;
    padding: 20px 25px;
    background: #0f172a;
    border-radius: 12px;
    border-left: 5px solid;
}
.queue-item.emergency {
    border-left-color: #ef4444;
}
.queue-item.urgent {
    border-left-color: #f97316;
}
.queue-item.nonurgent {
    border-left-color: #22c55e;
}
.queue-item .qnum {
    font-size: 36px;
    font-weight: 800;
    min-width: 80px;
}
.queue-item .info {
    flex: 1;
}
.queue-item .name {
    font-size: 22px;
    font-weight: 600;
}
.queue-item .priority {
    font-size: 14px;
    color: #94a3b8;
    margin-top: 5px;
}
.queue-section + .queue-section {
    border-top: 1px solid #334155;
    margin-top: 24px;
    padding-top: 24px;
}
.queue-section-heading {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 14px;
}
.queue-section-heading h3 {
    font-size: 22px;
}
.queue-section-tag {
    border-radius: 6px;
    padding: 5px 10px;
    font-size: 13px;
    font-weight: 700;
    white-space: nowrap;
}
.queue-section-tag.emergency {
    background: rgba(239,68,68,.15);
    color: #f87171;
}
.queue-section-tag.urgent {
    background: rgba(249,115,22,.15);
    color: #fb923c;
}
.queue-section-tag.nonurgent {
    background: rgba(34,197,94,.15);
    color: #4ade80;
}
.queue-item.urgent .qnum {
    color: #fb923c;
}
.queue-item.nonurgent .qnum {
    color: #4ade80;
}
.stats-bar {
    background: #1e293b;
    padding: 30px 40px;
    border-top: 3px solid #334155;
    display: flex;
    justify-content: center;
    gap: 60px;
}
.stat {
    text-align: center;
}
.stat .num {
    font-size: 48px;
    font-weight: 800;
    color: #3b82f6;
}
.stat .label {
    font-size: 18px;
    color: #94a3b8;
    margin-top: 5px;
}
.stat.emergency .num {
    color: #ef4444;
}
.empty {
    color: #64748b;
    font-size: 24px;
    text-align: center;
    padding: 40px;
}
</style>
</head>
<body>
    <div class="header">
        <div class="header-brand">
            <img src="assets/medcon-logo.jpg?v=<?= filemtime(__DIR__.'/assets/medcon-logo.jpg') ?>" alt="Bago City Hospital logo">
            <h1>MedCon - Patient Queue</h1>
        </div>
        <div class="time" id="clock" style="text-align:right;">
            <div style="font-size:24px;color:#f1f5f9;" id="time-display"><?= date('g:i:s A') ?></div>
            <div style="font-size:16px;color:#94a3b8;" id="date-display"><?= date('l, F j, Y') ?></div>
        </div>
    </div>
    
    <div class="main">
        <div class="next-queue">
            <section class="queue-section">
                <div class="queue-section-heading">
                    <h3>Emergency Cases</h3>
                    <span class="queue-section-tag emergency">Immediate attention</span>
                </div>
                <?php if($emergencyCount>0): ?>
                    <div class="queue-item emergency">
                        <div class="qnum">ER NOW</div>
                        <div class="info">
                            <div class="priority">No regular queue number. Patient is directed immediately to the Emergency Room.</div>
                        </div>
                        <span class="queue-section-tag emergency"><?= $emergencyCount ?> active</span>
                    </div>
                <?php else: ?><div class="empty">No active emergency cases</div><?php endif; ?>
            </section>

            <section class="queue-section">
                <div class="queue-section-heading">
                    <h3>Urgent Cases</h3>
                    <span class="queue-section-tag urgent">Priority queue</span>
                </div>
                <div class="queue-list">
                    <?php if($urgentPatients): ?>
                        <?php foreach($urgentPatients as $patient): ?>
                            <div class="queue-item urgent">
                                <div class="qnum"><?= clean(queueCode($patient['queue_class'],$patient['queue_number'])) ?></div>
                                <div class="info"><div class="priority">Priority assessment according to hospital protocol.</div></div>
                                <span class="queue-section-tag urgent">Urgent</span>
                            </div>
                        <?php endforeach; ?>
                    <?php else: ?><div class="empty">No urgent patients waiting</div><?php endif; ?>
                </div>
            </section>

            <section class="queue-section">
                <div class="queue-section-heading">
                    <h3>Non-Urgent Cases</h3>
                    <span class="queue-section-tag nonurgent">Regular queue</span>
                </div>
                <div class="queue-list">
                    <?php if($nonUrgentPatients): ?>
                        <?php foreach($nonUrgentPatients as $patient): ?>
                            <div class="queue-item nonurgent">
                                <div class="qnum"><?= clean(queueCode($patient['queue_class'],$patient['queue_number'])) ?></div>
                                <div class="info"><div class="priority">Follows the regular patient queue.</div></div>
                                <span class="queue-section-tag nonurgent">Non-Urgent</span>
                            </div>
                        <?php endforeach; ?>
                    <?php else: ?><div class="empty">No non-urgent patients waiting</div><?php endif; ?>
                </div>
            </section>
        </div>
        
        <!-- NOW SERVING -->
        <div class="now-serving" style="border: 4px solid #22c55e; height: fit-content;">
            <h2>Now Serving</h2>
            <?php if ($nowServing): 
                $dept = ($nowServing['disposition'] === 'ER Referral' || $nowServing['ai_class'] === 'EMERGENCY') ? 'EMERGENCY' : 'OPD';
                $servingCode=queueCode($nowServing['queue_class'],$nowServing['queue_number']);
            ?>
                <div class="number"><?= clean($servingCode) ?></div>
                <div class="dept" style="font-size: 28px; font-weight: 700; margin-top: 15px; padding: 10px 30px; border-radius: 10px; display: inline-block; background: <?= $dept === 'EMERGENCY' ? '#ef4444' : '#22c55e' ?>;"><?= $dept ?></div>
            <?php else: ?>
                <div class="empty">No patient currently being served</div>
            <?php endif; ?>
        </div>
    </div>
    
    <div class="stats-bar">
        <div class="stat">
            <div class="num"><?= $waitingCount ?></div>
            <div class="label">Total Waiting</div>
        </div>
        <div class="stat emergency">
            <div class="num"><?= $emergencyCount ?></div>
            <div class="label">Emergency</div>
        </div>
        <div class="stat" style="color:#f97316">
            <div class="num" style="color:#f97316"><?= $urgentCount ?></div>
            <div class="label">Urgent Waiting</div>
        </div>
        <div class="stat" style="color: #22c55e;">
            <div class="num"><?= $opdCount ?></div>
            <div class="label">Non-Urgent Waiting</div>
        </div>
    </div>
    
    <script>
        function updateClock() {
            const now = new Date();
            const timeString = now.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit', second: '2-digit', hour12: true });
            const dateString = now.toLocaleDateString('en-US', { weekday: 'long', year: 'numeric', month: 'long', day: 'numeric' });
            document.getElementById('time-display').textContent = timeString;
            document.getElementById('date-display').textContent = dateString;
        }
        updateClock();
        setInterval(updateClock, 1000);
    </script>
</body>
</html>
