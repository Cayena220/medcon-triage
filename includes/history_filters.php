<?php
function patientHistoryFilters(): array {
    $text=static fn($name)=>is_string($_GET[$name]??null)?trim($_GET[$name]):'';
    $month=$text('month');
    $year=$text('year');
    $sort=$text('sort');
    return [
        'temporary_id'=>mb_substr($text('temporary_id'),0,80),
        'month'=>preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/D',$month)?$month:'',
        'year'=>preg_match('/^20\d{2}$/D',$year)?$year:'',
        'sort'=>in_array($sort,['oldest','name','priority'],true)?$sort:'newest',
    ];
}

function patientHistoryDateRange(array $filters): ?array {
    if($filters['month']!==''){
        $start=$filters['month'].'-01';
        return [$start,(new DateTimeImmutable($start))->format('Y-m-t')];
    }
    if($filters['year']!=='')return [$filters['year'].'-01-01',$filters['year'].'-12-31'];
    return null;
}

function patientHistoryOrder(array $filters): string {
    return match($filters['sort']){
        'oldest'=>'tr.created_at ASC,tr.id ASC',
        'name'=>'p.last_name ASC,p.first_name ASC,tr.created_at DESC,tr.id DESC',
        'priority'=>'CASE WHEN tr.dss_category BETWEEN 1 AND 5 THEN tr.dss_category ELSE 6 END,tr.created_at DESC,tr.id DESC',
        default=>'tr.created_at DESC,tr.id DESC',
    };
}

function renderPatientHistoryFilters(array $filters): void {
    ?>
    <label>Temporary ID <input type="search" name="temporary_id" value="<?= clean($filters['temporary_id']) ?>" placeholder="Exact temporary ID"></label>
    <label>Month <input type="month" name="month" value="<?= clean($filters['month']) ?>"></label>
    <label>Year <input type="number" min="2000" max="2099" name="year" value="<?= clean($filters['year']) ?>" placeholder="YYYY"></label>
    <label>Sort by <select name="sort">
      <?php foreach(['newest'=>'Newest first','oldest'=>'Oldest first','name'=>'Patient name','priority'=>'Triage priority'] as $value=>$label): ?>
      <option value="<?= $value ?>" <?= $filters['sort']===$value?'selected':'' ?>><?= $label ?></option>
      <?php endforeach; ?>
    </select></label>
    <?php
}
