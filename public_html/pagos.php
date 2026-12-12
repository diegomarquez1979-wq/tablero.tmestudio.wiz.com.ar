<?php
// Los pagos se ven dentro de cada cliente (pestaña Pagos de la ficha).
$c = (int)($_GET['cliente'] ?? 0);
header('Location: ' . ($c ? 'cliente.php?id=' . $c . '#pagos' : 'index.php'), true, 302);
