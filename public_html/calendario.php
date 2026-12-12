<?php
// El calendario ahora está dentro del Panel de control (index.php).
$q = array_intersect_key($_GET, ['m' => 1, 'd' => 1, 'imp' => 1]);
if (!empty($q['d'])) $q['f'] = 'todas';
header('Location: index.php' . ($q ? '?' . http_build_query($q) : '') . (!empty($q['d']) ? '#detalle' : ''), true, 302);
