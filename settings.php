<?php
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');
header('Access-Control-Allow-Origin: *');

$file = __DIR__ . '/nustatymai_db.json';
if (!file_exists($file) || filesize($file) < 5) {
    $file = __DIR__ . '/nustatymai.json';
}

$data = [];
if (file_exists($file)) {
    $data = json_decode(@file_get_contents($file), true) ?: [];
}

// Užpildome numatytąsias reikšmes TIK jei jų trūksta faile (neperrašome admin išsaugotų pakeitimų!)
if (!isset($data['promo']) || !is_array($data['promo'])) {
    $data['promo'] = ['enabled' => false, 'discount' => 5, 'apply_to_coupons' => false];
}

if (!isset($data['hours']) || !is_array($data['hours'])) {
    $data['hours'] = [
        'workdays' => 'I–IV: Nedirbame',
        'friday' => '09:00 - 24:00',
        'saturday' => '09:00 - 24:00',
        'sunday' => '09:00 - 20:00',
        'note' => 'Rezervacija internetu privaloma iš anksto.'
    ];
}

if (!isset($data['schedule']) || !is_array($data['schedule'])) {
    $data['schedule'] = ['days' => [], 'custom_dates' => []];
}
if (!isset($data['schedule']['days']) || !is_array($data['schedule']['days'])) {
    $data['schedule']['days'] = [];
}
if (!isset($data['schedule']['custom_dates']) || !is_array($data['schedule']['custom_dates'])) {
    $data['schedule']['custom_dates'] = [];
}

$defaultDays = [
    '1' => ['name' => 'Pirmadienis', 'enabled' => false, 'start' => 0, 'end' => 0],
    '2' => ['name' => 'Antradienis', 'enabled' => false, 'start' => 0, 'end' => 0],
    '3' => ['name' => 'Trečiadienis', 'enabled' => false, 'start' => 0, 'end' => 0],
    '4' => ['name' => 'Ketvirtadienis', 'enabled' => false, 'start' => 0, 'end' => 0],
    '5' => ['name' => 'Penktadienis', 'enabled' => true, 'start' => 9, 'end' => 24],
    '6' => ['name' => 'Šeštadienis', 'enabled' => true, 'start' => 9, 'end' => 24],
    '0' => ['name' => 'Sekmadienis', 'enabled' => true, 'start' => 9, 'end' => 20]
];
foreach ($defaultDays as $dKey => $dDef) {
    if (!isset($data['schedule']['days'][$dKey]) || !is_array($data['schedule']['days'][$dKey])) {
        $data['schedule']['days'][$dKey] = $dDef;
    }
}

echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
exit;
