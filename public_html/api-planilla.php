<?php
// El envío desde las planillas de Google Sheets se dio de baja: el resumen se arma con los datos del dashboard.
http_response_code(410);
header('Content-Type: application/json; charset=utf-8');
echo json_encode(['ok' => false, 'error' => 'El dashboard ya no recibe datos de las planillas.']);
