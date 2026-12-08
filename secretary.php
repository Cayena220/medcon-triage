<?php
// Keep existing bookmarks working after the department nurse role rename.
$query=http_build_query(array_intersect_key($_GET,['day'=>true]));
header('Location: department_nurse.php'.($query!==''?'?'.$query:''),true,302);
exit;
