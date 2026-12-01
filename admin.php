<?php
// Griežtas talpyklos (cache) draudimas naršyklei ir Hostinger LiteSpeed serveriui
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");
header("Expires: 0");
header("X-LiteSpeed-Cache-Control: no-cache, no-store");

session_start();

// Administratoriaus slaptažodis (galite bet kada pakeisti)
define('ADMIN_PASSWORD', 'Cerkute.08310228');

// Atsijungimas
if (isset($_GET['logout'])) {
    session_destroy();
    header('Location: admin.php');
    exit;
}

// Prisijungimo tikrinimas
if (isset($_POST['login_pass'])) {
    if ($_POST['login_pass'] === ADMIN_PASSWORD) {
        $_SESSION['admin_logged'] = true;
        header('Location: admin.php');
        exit;
    } else {
        $login_error = "Neteisingas slaptažodis!";
    }
}

// Failai duomenų saugojimui (pirminis ir apsaugotas DB failas, kurio Git niekada neperrašo)
$resFile        = __DIR__ . '/rezervacijos.json';
$resDbFile      = __DIR__ . '/rezervacijos_db.json';
$kupFile        = __DIR__ . '/kuponai.json';
$kupDbFile      = __DIR__ . '/kuponai_db.json';
$settingsFile   = __DIR__ . '/nustatymai.json';
$settingsDbFile = __DIR__ . '/nustatymai_db.json';
require_once __DIR__ . '/baras_helper.php';

// Saugus duomenų įrašymas su teisių užtikrinimu ir LOCK_EX
function saveData($file, $data) {
    if (file_exists($file)) {
        @chmod($file, 0666);
    }
    // Jei tai skaitinis sąrašas, perindeksuojame; jei asociatyvus masyvas (objektas), išsaugome raktus
    $isIndexed = is_array($data) && (empty($data) || array_keys($data) === range(0, count($data) - 1));
    $payload = $isIndexed ? array_values($data) : $data;
    $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    $res = @file_put_contents($file, $json, LOCK_EX);
    if ($res === false) {
        $res = @file_put_contents($file, $json);
    }
    if ($res !== false) {
        @chmod($file, 0666);
    } else {
        error_log("THROW_HOUSE: Nepavyko įrašyti į failą: " . $file);
    }
    return $res !== false;
}

// Atsparus duomenų užkrovimas: jei rezervacijos.json buvo perrašytas Git repozitorijos, atkuriame iš rezervacijos_db.json
function loadReservationsData($resFile, $resDbFile) {
    $main = file_exists($resFile) ? (json_decode(@file_get_contents($resFile), true) ?: []) : [];
    $db = file_exists($resDbFile) ? (json_decode(@file_get_contents($resDbFile), true) ?: []) : [];

    // Prioritetas failui su daugiau įrašų (kad Git deploy niekada neištrintų sukurtų rezervacijų)
    if (count($db) > count($main)) {
        $data = $db;
        saveData($resFile, $data); // Atstatome ir rezervacijos.json
    } elseif (!empty($main)) {
        $data = $main;
        saveData($resDbFile, $data); // Sinchronizuojame į rezervacijos_db.json
    } else {
        $data = !empty($db) ? $db : [];
    }
    $data = is_array($data) ? $data : [];
    cancelExpiredPendingReservationsAdmin($data, $resFile, $resDbFile);
    return $data;
}

/**
 * Automatiškai atšaukia rezervacijas, kurių klientas neapmokėjo per 10 minučių
 */
function cancelExpiredPendingReservationsAdmin(&$reservations, $resFile, $resDbFile) {
    $changed = false;
    $now = time();
    foreach ($reservations as &$r) {
        $st = $r['status'] ?? '';
        if ($st === 'Laukiama apmokėjimo') {
            $createdAtTs = !empty($r['created_at']) ? strtotime($r['created_at']) : 0;
            if ($createdAtTs > 0 && ($now - $createdAtTs) > 10 * 60) {
                $r['status'] = 'Atšaukta (Neapmokėta per 10 min.)';
                $changed = true;
            }
        }
    }
    unset($r);
    if ($changed) {
        saveReservationsData($resFile, $resDbFile, $reservations);
    }
}

function saveReservationsData($resFile, $resDbFile, $data) {
    $r1 = saveData($resFile, $data);
    $r2 = saveData($resDbFile, $data);
    return ($r1 || $r2);
}

function loadCouponsData($kupFile, $kupDbFile) {
    $main = file_exists($kupFile) ? (json_decode(@file_get_contents($kupFile), true) ?: []) : [];
    $db = file_exists($kupDbFile) ? (json_decode(@file_get_contents($kupDbFile), true) ?: []) : [];

    if (count($db) > count($main)) {
        $data = $db;
        saveData($kupFile, $data);
    } elseif (!empty($main)) {
        $data = $main;
        saveData($kupDbFile, $data);
    } else {
        $data = !empty($db) ? $db : [];
    }
    return is_array($data) ? $data : [];
}

function saveCouponsData($kupFile, $kupDbFile, $data) {
    $r1 = saveData($kupFile, $data);
    $r2 = saveData($kupDbFile, $data);
    return ($r1 || $r2);
}

function getDefaultSettings() {
    return [
        'promo' => [
            'enabled' => false,
            'discount' => 5,
            'title' => '🔥 ŽAIBIŠKA AKCIJA: -5 € VISOMS REZERVACIJOMS IR KUPONAMS!',
            'subtitle' => 'Šiuo metu atliekamoms rezervacijoms ir dovanų kuponams nuolaida pritaikoma automatiškai.',
            'end_time' => date('Y-m-d\TH:i:s', strtotime('+48 hours')),
            'apply_to_coupons' => false
        ],
        'banner' => [
            'enabled' => false,
            'text' => '🔥 Dėmesio: Šį savaitgalį dirbame ilgiau! Rezervuokite laiką iš anksto.',
            'btn_text' => 'Rezervuoti laiką ➔',
            'btn_link' => '#rezervacija',
            'bg_color' => '#b8141b',
            'text_color' => '#08050e'
        ],
        'contacts' => [
            'phone' => '+370 619 88009',
            'phone_raw' => '+37061988009',
            'email' => 'info@throwhouse.lt',
            'address' => 'Pramonės g. 15, Šiauliai (2-as aukštas)',
            'coordinates' => '55.910730, 23.315700',
            'google_maps_url' => 'https://www.google.com/maps?q=55.910730,23.315700',
            'waze_url' => 'https://waze.com/ul?ll=55.910730,23.315700&navigate=yes',
            'instagram_url' => 'https://www.instagram.com/throwhousesiauliai/',
            'facebook_url' => 'https://www.facebook.com/p/ThrowHouse-%C5%A0iauliai-61594304310440/',
            'tiktok_url' => 'https://www.tiktok.com/@throwhousesiauliai?is_from_webapp=1&sender_device=pc'
        ],
        'hours' => [
            'workdays' => 'I–IV: Nedirbame',
            'friday' => '09:00 - 24:00',
            'saturday' => '09:00 - 24:00',
            'sunday' => '09:00 - 20:00',
            'note' => 'Rezervacija internetu privaloma iš anksto.'
        ],
        'schedule' => [
            'days' => [
                '1' => ['name' => 'Pirmadienis', 'enabled' => false, 'start' => 0, 'end' => 0],
                '2' => ['name' => 'Antradienis', 'enabled' => false, 'start' => 0, 'end' => 0],
                '3' => ['name' => 'Trečiadienis', 'enabled' => false, 'start' => 0, 'end' => 0],
                '4' => ['name' => 'Ketvirtadienis', 'enabled' => false, 'start' => 0, 'end' => 0],
                '5' => ['name' => 'Penktadienis', 'enabled' => true, 'start' => 9, 'end' => 24],
                '6' => ['name' => 'Šeštadienis', 'enabled' => true, 'start' => 9, 'end' => 24],
                '0' => ['name' => 'Sekmadienis', 'enabled' => true, 'start' => 9, 'end' => 20]
            ],
            'custom_dates' => []
        ],
        'prices' => [
            'rage_price' => 30,
            'rage_duration' => '1 val.',
            'rage_dishes' => 30,
            'rage_desc' => '1 valandos streso iškrovos sesija',
            'axe_price' => 30,
            'axe_duration' => '1 val.',
            'axe_desc' => '1 valandos taiklumo ir azarto rungtys',
            'combo_price' => 50,
            'combo_duration' => '2 val.',
            'combo_desc' => 'Kirvių mėtymas + Pykčio kambarys kartu!',
            'extra_dish_price' => 0.60,
            'pricing_subtitle' => 'Visi apsaugos reikmenys, instruktažas ir reikalingas inventorius įskaičiuotas į kainą.'
        ],
        'faq' => [
            [
                'q' => 'Kiek indų suteikiama pykčio kambaryje ir ar galima užsisakyti daugiau?',
                'a' => 'Į standartinę 1 val. sesiją įskaičiuota 30 paruoštų indų (lėkštės, buteliai, keramika). Papildomus indus galima užsisakyti registruojantis arba vietoje po 0,60 € / vnt.'
            ],
            [
                'q' => 'Kiek žmonių gali dalyvauti vienoje rezervacijoje?',
                'a' => 'Vienoje rezervacijoje gali dalyvauti 1–4 asmenys (trukmė – 1 val.). Didesnėms grupėms (nuo 5 asm.) suderiname individualų pasiūlymą – susisiekite skiltyje „Kontaktai“.'
            ],
            [
                'q' => 'Kiek turite kirvių takelių ir pykčio kambarių?',
                'a' => 'Turime 2 atskirus kirvių mėtymo takelius ir 1 privatų pykčio kambarį. Vienos sesijos metu pykčio kambaryje būna tik jūsų kompanija.'
            ],
            [
                'q' => 'Kaip veikia dovanų kuponas ir kiek laiko galioja?',
                'a' => 'Kuponą su pasirinkta suma galite įsigyti tiesiogiai internetu per kelias minutes (PDF atsiunčiamas į el. paštą) arba atvykę pas mus vietoje. Kuponas galioja 6 mėnesius.'
            ],
            [
                'q' => 'Koks yra jūsų darbo laikas ir kada galima apsilankyti?',
                'a' => "V–VI: 09:00 – 24:00\nVII: 09:00 – 20:00\nApsilankymui būtina išankstinė registracija internetu."
            ],
            [
                'q' => 'Ką reikia apsirengti atvykstant?',
                'a' => 'Būtina uždara avalynė (sportbačiai ar batai) – su šlepetėmis ar basutėmis dalyvauti draudžiama. Visą apsauginę aprangą (kombinezonus, pirštines, šalmus su skydeliu) suteikiame vietoje.'
            ],
            [
                'q' => 'Ar ThrowHouse tinka bernvakariams, mergvakariams ar gimtadieniams?',
                'a' => 'Taip, organizuojame turnyrus ir šventes kompanijoms. Didesnėms grupėms suteikiame poilsio zoną užkandžiams ir gėrimams – susisiekite tiesiogiai dėl individualaus plano.'
            ]
        ]
    ];
}

function loadSettingsData($settingsFile, $settingsDbFile) {
    $default = getDefaultSettings();
    $main = file_exists($settingsFile) ? (json_decode(@file_get_contents($settingsFile), true) ?: []) : [];
    $db = file_exists($settingsDbFile) ? (json_decode(@file_get_contents($settingsDbFile), true) ?: []) : [];

    if (!empty($db) && is_array($db)) {
        $data = array_replace_recursive($default, $db);
        if (empty($main)) {
            saveData($settingsFile, $data);
        }
    } elseif (!empty($main) && is_array($main)) {
        $data = array_replace_recursive($default, $main);
        saveData($settingsDbFile, $data);
    } else {
        $data = $default;
        saveData($settingsFile, $data);
        saveData($settingsDbFile, $data);
    }
    return is_array($data) ? $data : $default;
}

function saveSettingsData($settingsFile, $settingsDbFile, $data) {
    $r1 = saveData($settingsFile, $data);
    $r2 = saveData($settingsDbFile, $data);
    return ($r1 || $r2);
}

// Datos konvertavimo pagalbininkas
function normalizeIso($dateStr) {
    $trimmed = trim($dateStr);
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed)) return $trimmed;
    $months = [
        'sausio' => '01', 'vasario' => '02', 'kovo' => '03', 'balandžio' => '04',
        'gegužės' => '05', 'birželio' => '06', 'liepos' => '07', 'rugpjūčio' => '08',
        'rugsėjo' => '09', 'spalio' => '10', 'lapkričio' => '11', 'gruodžio' => '12'
    ];
    if (preg_match('/(\d{4})\s*m\.\s*(\S+)\s*(\d{1,2})\s*d\./ui', $trimmed, $m)) {
        $year = $m[1];
        $monthName = mb_strtolower(trim($m[2]), 'UTF-8');
        $day = str_pad($m[3], 2, '0', STR_PAD_LEFT);
        $month = $months[$monthName] ?? '01';
        return "$year-$month-$day";
    }
    $ts = strtotime($trimmed);
    return $ts ? date('Y-m-d', $ts) : date('Y-m-d');
}

// Pagalbinė funkcija: ar įrašas yra administratoriaus uždarytas laikas (nedirbame blokas)
function isReservationBlock($r) {
    if (!empty($r['is_block'])) return true;
    if (($r['status'] ?? '') === 'Uždaryta') return true;
    if (str_starts_with($r['id'] ?? '', 'BLOCK-')) return true;
    $act = $r['activity'] ?? '';
    if (stripos($act, 'Uždaryt') !== false) return true;
    $name = $r['name'] ?? '';
    if (stripos($name, 'Uždarytas') !== false || stripos($name, 'Nedirbame') !== false) return true;
    return false;
}

// Pagalbinė funkcija: sužinoti konkrečios dienos darbo laiką iš nustatymų
function getWorkingHoursForDate($isoDate, $settings = null) {
    if (empty($settings)) {
        global $settingsFile, $settingsDbFile;
        $settings = function_exists('loadSettingsData') ? loadSettingsData($settingsFile, $settingsDbFile) : [];
    }
    $dayOfWeek = (string)date('w', strtotime($isoDate));

    // 1. Konkrečios datos speciali išimtis
    if (!empty($settings['schedule']['custom_dates'][$isoDate])) {
        $cd = $settings['schedule']['custom_dates'][$isoDate];
        return [
            'enabled' => !empty($cd['enabled']),
            'start' => intval($cd['start'] ?? 16),
            'end' => intval($cd['end'] ?? 22),
            'is_custom' => true,
            'source' => 'custom_date'
        ];
    }

    // 2. Savaitės dienos grafikas
    if (isset($settings['schedule']['days'][$dayOfWeek])) {
        $sd = $settings['schedule']['days'][$dayOfWeek];
        return [
            'enabled' => !empty($sd['enabled']),
            'start' => intval($sd['start'] ?? 16),
            'end' => intval($sd['end'] ?? 22),
            'is_custom' => false,
            'source' => 'weekly_day'
        ];
    }

    // 3. Numatytasis standartinis grafikas
    if ($dayOfWeek === '0') {
        return ['enabled' => true, 'start' => 9, 'end' => 20, 'is_custom' => false, 'source' => 'default'];
    } elseif ($dayOfWeek === '5' || $dayOfWeek === '6') {
        return ['enabled' => true, 'start' => 9, 'end' => 24, 'is_custom' => false, 'source' => 'default'];
    } else {
        return ['enabled' => true, 'start' => 16, 'end' => 22, 'is_custom' => false, 'source' => 'default'];
    }
}

// Jei prisijungęs - apdoroti veiksmus
if (!empty($_SESSION['admin_logged'])) {
    // API užklausa greitam baro užsakymų atnaujinimui (polling kas 10s)
    if (isset($_GET['api']) && $_GET['api'] === 'bar_orders_poll') {
        header('Content-Type: application/json; charset=utf-8');
        $bOrders = loadBarOrders();
        $paidCount = count(array_filter($bOrders, fn($o) => ($o['status'] ?? '') === 'Apmokėta'));
        echo json_encode(['paid_count' => $paidCount]);
        exit;
    }

    $reservations = loadReservationsData($resFile, $resDbFile);
    $coupons = loadCouponsData($kupFile, $kupDbFile);

    // 1. Keisti rezervacijos statusą
    if (isset($_POST['action']) && $_POST['action'] === 'update_res_status') {
        $resId = $_POST['res_id'] ?? '';
        $newStatus = $_POST['new_status'] ?? 'Patvirtinta';
        $redirectTab = $_POST['redirect_tab'] ?? 'kalendorius';
        $redirectDate = $_POST['redirect_date'] ?? '';

        $updatedRes = null;
        $prevStatus = '';
        foreach ($reservations as &$r) {
            if ($r['id'] === $resId) {
                $prevStatus = $r['status'] ?? '';
                $r['status'] = $newStatus;
                $updatedRes = $r;
                break;
            }
        }
        saveReservationsData($resFile, $resDbFile, $reservations);

        $mailNotice = '';
        // Jei statusas pakeistas į „Atšaukta“ – išsiunčiame pranešimą klientui
        if ($updatedRes && !empty($updatedRes['email']) && ($newStatus === 'Atšaukta' || $newStatus === 'Atsaukta')) {
            require_once __DIR__ . '/email_helper.php';
            $cancelHtml = renderCancelledReservationClientHtml($updatedRes);
            $cancelSub = "Rezervacija atšaukta [{$updatedRes['id']}] – ThrowHouse Šiauliai";
            $sent = sendThrowHouseMail($updatedRes['email'], $cancelSub, $cancelHtml);

            $emailCfg = loadEmailConfig();
            $adminTarget = !empty($emailCfg['admin_email']) ? $emailCfg['admin_email'] : 'info@throwhouse.lt';
            $cancelAdminHtml = renderCancelledReservationAdminHtml($updatedRes);
            sendThrowHouseMail($adminTarget, "✕ Rezervacija atšaukta [{$updatedRes['id']}]: {$updatedRes['name']}", $cancelAdminHtml);

            $mailNotice = $sent ? " Pranešimas apie atšaukimą išsiųstas klientui į {$updatedRes['email']}." : " (El. pašto siuntimas klientui nepavyko – sukonfigūruokite SMTP skiltyje El. paštas).";
        } elseif ($updatedRes && !empty($updatedRes['email']) && $newStatus === 'Patvirtinta' && ($prevStatus === 'Gauta' || empty($updatedRes['confirmation_sent']))) {
            // Jei statusas pakeistas į „Patvirtinta“ (pvz., po mokėjimo vietoje ar administratoriaus patvirtinimo)
            require_once __DIR__ . '/email_helper.php';
            $confirmHtml = renderNewReservationClientHtml($updatedRes);
            $confirmSub = "Rezervacijos patvirtinimas [{$updatedRes['id']}] – ThrowHouse Šiauliai";
            $sent = sendThrowHouseMail($updatedRes['email'], $confirmSub, $confirmHtml);
            if ($sent) {
                $nowStr = date('Y-m-d H:i');
                foreach ($reservations as &$r) {
                    if ($r['id'] === $resId) {
                        $r['confirmation_sent'] = $nowStr;
                        break;
                    }
                }
                saveReservationsData($resFile, $resDbFile, $reservations);
                $mailNotice = " Patvirtinimo el. laiškas sėkmingai išsiųstas klientui į {$updatedRes['email']}.";
            }
        }

        $_SESSION['admin_flash'] = "Rezervacijos ($resId) statusas sėkmingai atnaujintas į: $newStatus.$mailNotice";
        header('Location: admin.php?tab=' . urlencode($redirectTab) . ($redirectDate ? '&date=' . urlencode($redirectDate) : ''));
        exit;
    }

    // 2. Ištrinti rezervaciją
    if (isset($_POST['action']) && $_POST['action'] === 'delete_res') {
        $delId = $_POST['del_id'] ?? '';
        $redirectTab = $_POST['redirect_tab'] ?? 'kalendorius';
        $redirectDate = $_POST['redirect_date'] ?? '';

        $reservations = array_values(array_filter($reservations, function($r) use ($delId) {
            return ($r['id'] ?? '') !== $delId;
        }));
        saveReservationsData($resFile, $resDbFile, $reservations);
        $_SESSION['admin_flash'] = "Įrašas ($delId) sėkmingai ištrintas.";
        header('Location: admin.php?tab=' . urlencode($redirectTab) . ($redirectDate ? '&date=' . urlencode($redirectDate) : ''));
        exit;
    }

    // 3. Rankinė rezervacija iš administratoriaus pulto (pvz. skambučiu)
    if (isset($_POST['action']) && $_POST['action'] === 'add_manual_res') {
        $mName = htmlspecialchars(trim($_POST['m_name'] ?? 'Užsakymas telefonu'));
        $mPhone = htmlspecialchars(trim($_POST['m_phone'] ?? ''));
        $mEmail = htmlspecialchars(trim($_POST['m_email'] ?? ''));
        $mActivity = htmlspecialchars(trim($_POST['m_activity'] ?? 'Pykčio kambarys'));
        $mLane = htmlspecialchars(trim($_POST['m_lane'] ?? ''));
        $mCount = intval($_POST['m_count'] ?? 1);
        $mIsoDate = htmlspecialchars(trim($_POST['m_iso_date'] ?? date('Y-m-d')));
        $mTime = htmlspecialchars(trim($_POST['m_time'] ?? '16:00'));
        $mPrice = htmlspecialchars(trim($_POST['m_price'] ?? '30 €'));

        $newId = 'TH-' . strtoupper(substr(uniqid(), -6));
        if (stripos($mActivity, 'KOMBO') !== false) {
            $startH = intval($mTime);
            $t1 = sprintf('%02d:00', $startH);
            $tEnd = sprintf('%02d:00', $startH + 2);
            $mTime = "$t1 - $tEnd";
            if (!$mLane) $mLane = 'Takelis 1';
        }

        $nowStr = date('Y-m-d H:i');
        $newRes = [
            'id' => $newId,
            'created_at' => date('Y-m-d H:i:s'),
            'name' => $mName,
            'phone' => $mPhone,
            'email' => $mEmail,
            'activity' => $mActivity,
            'lane' => $mLane,
            'count' => $mCount,
            'date' => $mIsoDate,
            'iso_date' => $mIsoDate,
            'time' => $mTime,
            'price' => $mPrice,
            'payment' => 'Užsakymas telefonu (Mokės vietoje)',
            'status' => 'Patvirtinta',
            'confirmation_sent' => !empty($mEmail) ? $nowStr : ''
        ];
        $reservations[] = $newRes;
        saveReservationsData($resFile, $resDbFile, $reservations);

        $mailNotice = '';
        if (!empty($mEmail)) {
            require_once __DIR__ . '/email_helper.php';
            $clientHtml = renderNewReservationClientHtml($newRes);
            $clientSub = "Rezervacijos patvirtinimas [$newId] – ThrowHouse Šiauliai";
            $sent = sendThrowHouseMail($mEmail, $clientSub, $clientHtml);
            $mailNotice = $sent ? " Patvirtinimo el. laiškas išsiųstas klientui į $mEmail!" : " (Pastaba: El. laiško išsiųsti nepavyko, patikrinkite SMTP nustatymus).";
        }

        $_SESSION['admin_flash'] = "Nauja rezervacija ($newId) sėkmingai sukurta $mIsoDate $mTime!$mailNotice";
        header('Location: admin.php?tab=kalendorius&date=' . urlencode($mIsoDate));
        exit;
    }

    // 3a. Išsiųsti / pakartoti patvirtinimo el. laišką klientui
    if (isset($_POST['action']) && $_POST['action'] === 'send_confirmation_email') {
        $resId = $_POST['res_id'] ?? '';
        $redirectTab = $_POST['redirect_tab'] ?? 'rezervacijos';
        $redirectDate = $_POST['redirect_date'] ?? '';

        $targetRes = null;
        foreach ($reservations as &$r) {
            if (($r['id'] ?? '') === $resId) {
                $targetRes = &$r;
                break;
            }
        }

        if (!$targetRes) {
            $_SESSION['admin_flash_error'] = "Rezervacija ($resId) nerasta!";
        } elseif (empty($targetRes['email'])) {
            $_SESSION['admin_flash_error'] = "Rezervacija ($resId) neturi kliento el. pašto! Paspauskite „✏️ Redaguoti“ ir įrašykite el. paštą.";
        } else {
            require_once __DIR__ . '/email_helper.php';
            $confirmHtml = renderNewReservationClientHtml($targetRes);
            $confirmSub = "Rezervacijos patvirtinimas [{$targetRes['id']}] – ThrowHouse Šiauliai";
            $sent = sendThrowHouseMail($targetRes['email'], $confirmSub, $confirmHtml);
            if ($sent) {
                $nowStr = date('Y-m-d H:i');
                $targetRes['confirmation_sent'] = $nowStr;
                saveReservationsData($resFile, $resDbFile, $reservations);
                $_SESSION['admin_flash'] = "✉️ Patvirtinimo el. laiškas sėkmingai išsiųstas klientui į {$targetRes['email']} (Užsakymas $resId)!";
            } else {
                $_SESSION['admin_flash_error'] = "Nepavyko išsiųsti patvirtinimo el. laiško į {$targetRes['email']}. Patikrinkite SMTP nustatymus skiltyje „El. paštas“.";
            }
        }

        header('Location: admin.php?tab=' . urlencode($redirectTab) . ($redirectDate ? '&date=' . urlencode($redirectDate) : ''));
        exit;
    }

    // 3b. Išsiųsti padėkos ir Google atsiliepimo kvietimo el. laišką klientui
    if (isset($_POST['action']) && $_POST['action'] === 'send_review_request_email') {
        $resId = $_POST['res_id'] ?? '';
        $redirectTab = $_POST['redirect_tab'] ?? 'rezervacijos';
        $redirectDate = $_POST['redirect_date'] ?? '';

        $targetRes = null;
        foreach ($reservations as &$r) {
            if (($r['id'] ?? '') === $resId) {
                $targetRes = &$r;
                break;
            }
        }

        if (!$targetRes) {
            $_SESSION['admin_flash_error'] = "Rezervacija ($resId) nerasta!";
        } elseif (empty($targetRes['email'])) {
            $_SESSION['admin_flash_error'] = "Rezervacija ($resId) neturi kliento el. pašto! Paspauskite „✏️ Redaguoti“ ir įrašykite el. paštą.";
        } else {
            require_once __DIR__ . '/email_helper.php';
            $reviewHtml = renderReviewRequestEmailHtml($targetRes);
            $reviewSub = "Ačiū, kad apsilankėte ThrowHouse Šiauliai! 🔥 Kaip sekėsi?";
            $sent = sendThrowHouseMail($targetRes['email'], $reviewSub, $reviewHtml);
            if ($sent) {
                $nowStr = date('Y-m-d H:i');
                $targetRes['review_email_sent'] = $nowStr;
                saveReservationsData($resFile, $resDbFile, $reservations);
                $_SESSION['admin_flash'] = "⭐ Padėkos ir atsiliepimo kvietimo el. laiškas sėkmingai išsiųstas į {$targetRes['email']} (Užsakymas $resId)!";
            } else {
                $_SESSION['admin_flash_error'] = "Nepavyko išsiųsti atsiliepimo el. laiško į {$targetRes['email']}. Patikrinkite SMTP nustatymus skiltyje „El. paštas“.";
            }
        }

        header('Location: admin.php?tab=' . urlencode($redirectTab) . ($redirectDate ? '&date=' . urlencode($redirectDate) : ''));
        exit;
    }

    // 4. Keisti kupono statusą (Aktyvus / Panaudotas)
    if (isset($_POST['action']) && $_POST['action'] === 'toggle_coupon') {
        $code = $_POST['coupon_code'] ?? '';
        foreach ($coupons as &$c) {
            if ($c['code'] === $code) {
                $c['status'] = ($c['status'] === 'Panaudotas') ? 'Aktyvus' : 'Panaudotas';
                $c['used_at'] = ($c['status'] === 'Panaudotas') ? date('Y-m-d H:i') : null;
                break;
            }
        }
        saveCouponsData($kupFile, $kupDbFile, $coupons);
        $_SESSION['admin_flash'] = "Kupono ($code) būsena sėkmingai atnaujinta.";
        header('Location: admin.php?tab=kuponai');
        exit;
    }

    // 4b. Ištrinti kuponą
    if (isset($_POST['action']) && $_POST['action'] === 'delete_coupon') {
        $code = trim($_POST['coupon_code'] ?? '');
        $found = false;
        $coupons = array_values(array_filter($coupons, function($c) use ($code, &$found) {
            if (($c['code'] ?? '') === $code) {
                $found = true;
                return false;
            }
            return true;
        }));
        saveCouponsData($kupFile, $kupDbFile, $coupons);
        $_SESSION['admin_flash'] = $found ? "Dovanų kuponas ($code) sėkmingai ištrintas." : "Kuponas ($code) nerastas.";
        header('Location: admin.php?tab=kuponai');
        exit;
    }

    // 4c. Keisti fizinio kupono siuntimo būseną (Laukiama išsiuntimo / Išsiųsta)
    if (isset($_POST['action']) && $_POST['action'] === 'toggle_delivery_status') {
        $code = trim($_POST['coupon_code'] ?? '');
        $newStatus = '';
        foreach ($coupons as &$c) {
            if (($c['code'] ?? '') === $code) {
                $currentStatus = $c['delivery_status'] ?? 'Laukiama išsiuntimo';
                $c['delivery_status'] = ($currentStatus === 'Išsiųsta') ? 'Laukiama išsiuntimo' : 'Išsiųsta';
                $newStatus = $c['delivery_status'];
                if ($newStatus === 'Išsiųsta') {
                    $c['shipped_at'] = date('Y-m-d H:i');
                } else {
                    unset($c['shipped_at']);
                }
                break;
            }
        }
        saveCouponsData($kupFile, $kupDbFile, $coupons);
        $_SESSION['admin_flash'] = "Fizinio kupono ($code) siuntimo būsena pakeista į: $newStatus.";
        header('Location: admin.php?tab=kuponai');
        exit;
    }

    // 5. Rankinis kupono sukūrimas iš admin panelės
    if (isset($_POST['action']) && $_POST['action'] === 'create_coupon') {
        $amount = intval($_POST['amount'] ?? 25);
        $buyer = htmlspecialchars($_POST['buyer'] ?? 'Admin sukurtas');
        $newCode = 'TH-KUP-' . rand(1000, 9999);
        $coupons[] = [
            'code' => $newCode,
            'amount' => $amount,
            'buyer' => $buyer,
            'recipient' => htmlspecialchars($_POST['recipient'] ?? ''),
            'created_at' => date('Y-m-d H:i'),
            'expires_at' => date('Y-m-d', strtotime('+6 months')),
            'status' => 'Aktyvus'
        ];
        saveCouponsData($kupFile, $kupDbFile, $coupons);
        $_SESSION['admin_flash'] = "Naujas dovanų kuponas ($newCode) sėkmingai sukurtas!";
        header('Location: admin.php?tab=kuponai');
        exit;
    }

    // 5.5. Išsiųsti bandomąjį dovanų kuponą su PDF į nurodytą el. paštą
    if (isset($_POST['action']) && $_POST['action'] === 'send_test_coupon') {
        require_once __DIR__ . '/email_helper.php';
        require_once __DIR__ . '/pdf_helper.php';

        $targetEmail = filter_var(trim($_POST['test_coupon_email'] ?? ''), FILTER_VALIDATE_EMAIL);
        $amount = intval($_POST['amount'] ?? 50);
        if ($amount <= 0) $amount = 50;

        if (!$targetEmail) {
            $_SESSION['admin_flash'] = "Klaida: Nurodykite teisingą gavėjo el. pašto adresą!";
            header('Location: admin.php?tab=kuponai');
            exit;
        }

        $testCode = 'TH-TEST-' . rand(1000, 9999);
        $expiresAt = date('Y-m-d', strtotime('+6 months'));

        $couponData = [
            'id' => $testCode,
            'code' => $testCode,
            'amount' => $amount,
            'buyer' => 'ThrowHouse Administratorius',
            'recipient' => 'Bandomasis Gavėjas',
            'expires_at' => $expiresAt,
            'greeting' => 'Tai bandomasis ThrowHouse Šiauliai dovanų kuponas sistemos patikrinimui!'
        ];

        $pdfAttachment = [];
        try {
            $pdfContent = generateThrowHouseCouponPdf($testCode, $amount, $expiresAt, $couponData['buyer'], $couponData['recipient']);
            if (!empty($pdfContent)) {
                $pdfAttachment[] = [
                    'filename' => "ThrowHouse_Kuponas_{$testCode}.pdf",
                    'data' => $pdfContent,
                    'content' => $pdfContent,
                    'type' => 'application/pdf'
                ];
            }
        } catch (\Throwable $e) {
            @file_put_contents(__DIR__ . '/pdf_error.log', date('Y-m-d H:i:s') . " | Test coupon PDF klaida: " . $e->getMessage() . "\n", FILE_APPEND);
        }

        $voucherHtml = renderVoucherHtml($couponData);
        $subject = "Jūsų ThrowHouse Šiauliai dovanų kuponas [$testCode] ($amount €) [BANDYMAS]";

        $sent = sendThrowHouseMail($targetEmail, $subject, $voucherHtml, 'info@throwhouse.lt', 'ThrowHouse Dovanų Kuponai', $pdfAttachment);

        if ($sent) {
            $_SESSION['admin_flash'] = "✓ Bandomasis dovanų kuponas ($testCode) su PDF prisegtuku sėkmingai išsiųstas į $targetEmail!";
        } else {
            $_SESSION['admin_flash'] = "Nepavyko išsiųsti laiško į $targetEmail. Patikrinkite SMTP nustatymus skiltyje „El. paštas (SMTP)“.";
        }
        header('Location: admin.php?tab=kuponai');
        exit;
    }

    // 6. Uždaryti / Atidaryti konkrečią valandą (arba konkrečią pramogą)
    if (isset($_POST['action']) && $_POST['action'] === 'toggle_slot_block') {
        $targetDate = htmlspecialchars(trim($_POST['b_date'] ?? ''));
        $targetTime = htmlspecialchars(trim($_POST['b_time'] ?? ''));
        $targetType = htmlspecialchars(trim($_POST['b_target'] ?? 'all')); // 'all', 'rage', 'axe'
        $doBlock = intval($_POST['b_block'] ?? 1); // 1 = uždaryti, 0 = atidaryti
        $redirectTab = $_POST['redirect_tab'] ?? 'kalendorius';
        $redirectDate = $_POST['redirect_date'] ?? $targetDate;

        $targetStartH = intval($targetTime);
        $targetHourStr = sprintf('%02d:00', $targetStartH);

        if ($doBlock === 0) {
            // ATIDARYTI LAIKĄ: ištriname blokus
            $reservations = array_values(array_filter($reservations, function($r) use ($targetDate, $targetHourStr, $targetType) {
                $rIso = !empty($r['iso_date']) ? $r['iso_date'] : normalizeIso($r['date'] ?? '');
                if ($rIso !== $targetDate) return true;

                $rH = sprintf('%02d:00', intval($r['time'] ?? ''));
                if ($rH !== $targetHourStr) return true;

                $isBlock = (!empty($r['is_block']) || ($r['status'] ?? '') === 'Uždaryta' || stripos($r['activity'] ?? '', 'Uždaryt') !== false);
                if (!$isBlock) return true;

                $act = $r['activity'] ?? '';
                if ($targetType === 'rage') {
                    return stripos($act, 'Pykčio') === false && stripos($act, 'Visos') === false;
                }
                if ($targetType === 'axe') {
                    return stripos($act, 'Kirvių') === false && stripos($act, 'Visos') === false;
                }
                return false; // 'all' -> šalina visus šios valandos blokus
            }));
            $_SESSION['admin_flash'] = "Valanda $targetHourStr ($targetDate) sėkmingai ATIDARYTA!";
        } else {
            // UŽDARYTI LAIKĄ: sukuriame bloko įrašą
            $blockId = 'BLOCK-' . strtoupper(substr(uniqid(), -6));
            $activityTitle = 'Uždarytas laikas (Visos pramogos)';
            $lane = '';
            if ($targetType === 'rage') {
                $activityTitle = 'Pykčio kambarys (Uždaryta admin)';
            } elseif ($targetType === 'axe') {
                $activityTitle = 'Kirvių mėtymas (Uždaryta admin)';
                $lane = 'Visi takeliai';
            }

            $reservations[] = [
                'id' => $blockId,
                'created_at' => date('Y-m-d H:i:s'),
                'name' => '🔒 Uždarytas laikas (Admin)',
                'phone' => '-',
                'email' => '-',
                'activity' => $activityTitle,
                'lane' => $lane,
                'count' => 0,
                'date' => $targetDate,
                'iso_date' => $targetDate,
                'time' => $targetHourStr,
                'price' => '0 €',
                'status' => 'Uždaryta',
                'is_block' => true,
                'note' => 'Uždaryta administratoriaus rankiniu būdu'
            ];
            $_SESSION['admin_flash'] = "Valanda $targetHourStr ($targetDate) sėkmingai UŽDARYTA (Nedirbame)!";
        }

        saveReservationsData($resFile, $resDbFile, $reservations);
        header('Location: admin.php?tab=' . urlencode($redirectTab) . '&date=' . urlencode($redirectDate));
        exit;
    }

    // 7. Uždaryti / Atidaryti visą dieną
    if (isset($_POST['action']) && $_POST['action'] === 'toggle_day_block') {
        $targetDate = htmlspecialchars(trim($_POST['b_date'] ?? ''));
        $doBlock = intval($_POST['b_block'] ?? 1); // 1 = uždaryti dieną, 0 = atidaryti dieną
        $redirectTab = $_POST['redirect_tab'] ?? 'kalendorius';
        $redirectDate = $_POST['redirect_date'] ?? $targetDate;

        // Pirmiausia išvalome esamus šios dienos blokus
        $reservations = array_values(array_filter($reservations, function($r) use ($targetDate) {
            $rIso = !empty($r['iso_date']) ? $r['iso_date'] : normalizeIso($r['date'] ?? '');
            if ($rIso !== $targetDate) return true;
            $isBlock = (!empty($r['is_block']) || ($r['status'] ?? '') === 'Uždaryta' || stripos($r['activity'] ?? '', 'Uždaryt') !== false);
            return !$isBlock;
        }));

        $adminSettings = loadSettingsData($settingsFile, $settingsDbFile);
        $wh = getWorkingHoursForDate($targetDate, $adminSettings);

        if ($doBlock === 1) {
            // Pridedame blokus visoms dienos darbo valandoms
            $startH = !empty($wh['enabled']) ? intval($wh['start']) : 0;
            $endH = !empty($wh['enabled']) ? max($startH, intval($wh['end']) - 1) : 23;

            for ($h = $startH; $h <= $endH; $h++) {
                $hStr = sprintf('%02d:00', $h);
                $reservations[] = [
                    'id' => 'BLOCK-' . strtoupper(substr(uniqid(), -6)),
                    'created_at' => date('Y-m-d H:i:s'),
                    'name' => '🔒 Visa diena uždaryta (Admin)',
                    'phone' => '-',
                    'email' => '-',
                    'activity' => 'Uždarytas laikas (Visos pramogos)',
                    'lane' => 'Visi takeliai',
                    'count' => 0,
                    'date' => $targetDate,
                    'iso_date' => $targetDate,
                    'time' => $hStr,
                    'price' => '0 €',
                    'status' => 'Uždaryta',
                    'is_block' => true,
                    'note' => 'Visa diena uždaryta administratoriaus'
                ];
            }
            $_SESSION['admin_flash'] = "Visa diena ($targetDate) sėkmingai UŽDARYTA (klientams rodoma kaip užimta)!";
        } else {
            // Jei ši diena pagal grafiką buvo išjungta (pvz., I–IV), automatiškai ją atidarome (00:00–24:00 arba 09:00–24:00)
            if (empty($wh['enabled']) || intval($wh['end']) <= intval($wh['start'])) {
                if (!isset($adminSettings['schedule'])) {
                    $adminSettings['schedule'] = ['days' => [], 'custom_dates' => []];
                }
                $adminSettings['schedule']['custom_dates'][$targetDate] = [
                    'enabled' => true,
                    'start' => 9,
                    'end' => 24,
                    'note' => 'Atidaryta administratoriaus'
                ];
                saveSettingsData($settingsFile, $settingsDbFile, $adminSettings);
                $_SESSION['admin_flash'] = "Visa diena ($targetDate) sėkmingai ATIDARYTA darbui (09:00 – 24:00)! Jei reikia nakties ar kitų valandų, pasirinkite Nuo / Iki viršuje.";
            } else {
                $_SESSION['admin_flash'] = "Visa diena ($targetDate) sėkmingai ATIDARYTA darbui!";
            }
        }

        saveReservationsData($resFile, $resDbFile, $reservations);
        header('Location: admin.php?tab=' . urlencode($redirectTab) . '&date=' . urlencode($redirectDate));
        exit;
    }

    // 7.1. Keisti / Atidaryti dienos darbo laiką (visiems ar vienai dienai)
    if (isset($_POST['action']) && $_POST['action'] === 'save_day_hours') {
        $targetDate = htmlspecialchars(trim($_POST['target_date'] ?? ''));
        $targetDayOfWeek = strval(intval($_POST['target_day_of_week'] ?? date('w', strtotime($targetDate))));
        $startH = max(0, min(23, intval($_POST['h_start'] ?? 16)));
        $endH = max($startH + 1, min(24, intval($_POST['h_end'] ?? 22)));
        $scope = trim($_POST['h_scope'] ?? 'weekly');

        $settings = loadSettingsData($settingsFile, $settingsDbFile);
        if (!isset($settings['schedule'])) {
            $settings['schedule'] = ['days' => [], 'custom_dates' => []];
        }

        $dayNames = ['0' => 'Sekmadienis', '1' => 'Pirmadienis', '2' => 'Antradienis', '3' => 'Trečiadienis', '4' => 'Ketvirtadienis', '5' => 'Penktadienis', '6' => 'Šeštadienis'];
        $dayDatives = ['0' => 'Sekmadieniams', '1' => 'Pirmadieniams', '2' => 'Antradieniams', '3' => 'Trečiadieniams', '4' => 'Ketvirtadieniams', '5' => 'Penktadieniams', '6' => 'Šeštadieniams'];
        $dayName = $dayNames[$targetDayOfWeek] ?? 'Savaitės diena';
        $dativeName = $dayDatives[$targetDayOfWeek] ?? 'savaitės dienoms';

        if ($scope === 'weekly') {
            $settings['schedule']['days'][$targetDayOfWeek] = [
                'name' => $dayName,
                'enabled' => true,
                'start' => $startH,
                'end' => $endH
            ];
            if (isset($settings['schedule']['custom_dates'][$targetDate])) {
                unset($settings['schedule']['custom_dates'][$targetDate]);
            }
            saveSettingsData($settingsFile, $settingsDbFile, $settings);
            $_SESSION['admin_flash'] = "Savaitės grafikas atnaujintas! Visiems {$dativeName} nustatytas darbo laikas: {$startH}:00 – {$endH}:00 val.";
        } else {
            $settings['schedule']['custom_dates'][$targetDate] = [
                'enabled' => true,
                'start' => $startH,
                'end' => $endH,
                'note' => 'Išimtis nustatyta iš kalendoriaus'
            ];
            saveSettingsData($settingsFile, $settingsDbFile, $settings);
            $_SESSION['admin_flash'] = "Konkrečios dienos ($targetDate) darbo laikas atnaujintas: {$startH}:00 – {$endH}:00 val.";
        }

        header('Location: admin.php?tab=kalendorius&date=' . urlencode($targetDate));
        exit;
    }

    // 7.2. Atstatyti dienos darbo laiką į standartinį savaitės grafiką
    if (isset($_POST['action']) && $_POST['action'] === 'reset_day_hours') {
        $targetDate = htmlspecialchars(trim($_POST['target_date'] ?? ''));
        $settings = loadSettingsData($settingsFile, $settingsDbFile);
        if (isset($settings['schedule']['custom_dates'][$targetDate])) {
            unset($settings['schedule']['custom_dates'][$targetDate]);
            saveSettingsData($settingsFile, $settingsDbFile, $settings);
            $_SESSION['admin_flash'] = "Dienos ($targetDate) darbo laikas sugrąžintas į standartinį savaitės grafiką.";
        }
        header('Location: admin.php?tab=kalendorius&date=' . urlencode($targetDate));
        exit;
    }

    // 8. Redaguoti rezervaciją pilnai
    if (isset($_POST['action']) && $_POST['action'] === 'edit_reservation') {
        $editId = $_POST['edit_id'] ?? '';
        $redirectTab = $_POST['redirect_tab'] ?? 'kalendorius';
        $redirectDate = $_POST['redirect_date'] ?? '';

        $updatedRes = null;
        $oldDate = '';
        $oldTime = '';
        $oldStatus = '';

        foreach ($reservations as &$r) {
            if (($r['id'] ?? '') === $editId) {
                $oldDate = $r['date'] ?? '';
                $oldTime = $r['time'] ?? '';
                $oldStatus = $r['status'] ?? '';

                $r['name'] = htmlspecialchars(trim($_POST['e_name'] ?? $r['name']));
                $r['phone'] = htmlspecialchars(trim($_POST['e_phone'] ?? $r['phone']));
                $r['email'] = htmlspecialchars(trim($_POST['e_email'] ?? $r['email']));
                $r['activity'] = htmlspecialchars(trim($_POST['e_activity'] ?? $r['activity']));
                $r['lane'] = htmlspecialchars(trim($_POST['e_lane'] ?? ($r['lane'] ?? '')));
                $r['count'] = intval($_POST['e_count'] ?? ($r['count'] ?? 1));
                $newDate = htmlspecialchars(trim($_POST['e_date'] ?? $r['date']));
                $newTime = htmlspecialchars(trim($_POST['e_time'] ?? $r['time']));
                $newStatus = htmlspecialchars(trim($_POST['e_status'] ?? $r['status']));
                $r['date'] = $newDate;
                $r['iso_date'] = normalizeIso($newDate);
                $r['time'] = $newTime;
                $r['price'] = htmlspecialchars(trim($_POST['e_price'] ?? $r['price']));
                $r['status'] = $newStatus;
                if (!empty($r['iso_date'])) {
                    $redirectDate = $r['iso_date'];
                }
                $updatedRes = $r;
                break;
            }
        }
        saveReservationsData($resFile, $resDbFile, $reservations);

        $mailNotice = '';
        if ($updatedRes && !empty($updatedRes['email'])) {
            require_once __DIR__ . '/email_helper.php';
            // A. Jei statusas pakeistas į Atšaukta
            if (($newStatus === 'Atšaukta' || $newStatus === 'Atsaukta') && ($oldStatus !== 'Atšaukta' && $oldStatus !== 'Atsaukta')) {
                $cancelHtml = renderCancelledReservationClientHtml($updatedRes);
                $cancelSub = "Rezervacija atšaukta [{$updatedRes['id']}] – ThrowHouse Šiauliai";
                $sent = sendThrowHouseMail($updatedRes['email'], $cancelSub, $cancelHtml);

                $emailCfg = loadEmailConfig();
                $adminTarget = !empty($emailCfg['admin_email']) ? $emailCfg['admin_email'] : 'info@throwhouse.lt';
                $cancelAdminHtml = renderCancelledReservationAdminHtml($updatedRes);
                sendThrowHouseMail($adminTarget, "✕ Rezervacija atšaukta [{$updatedRes['id']}]: {$updatedRes['name']}", $cancelAdminHtml);

                $mailNotice = $sent ? " Pranešimas apie atšaukimą išsiųstas klientui ({$updatedRes['email']})." : "";
            } elseif ($newDate !== $oldDate || $newTime !== $oldTime) {
                // B. Jei pakeista data arba laikas
                $rescheduleHtml = renderRescheduledReservationClientHtml($updatedRes, $oldDate, $oldTime);
                $rescheduleSub = "Atnaujintas rezervacijos laikas [{$updatedRes['id']}] – ThrowHouse Šiauliai";
                $sent = sendThrowHouseMail($updatedRes['email'], $rescheduleSub, $rescheduleHtml);

                $emailCfg = loadEmailConfig();
                $adminTarget = !empty($emailCfg['admin_email']) ? $emailCfg['admin_email'] : 'info@throwhouse.lt';
                $rescheduleAdminHtml = renderRescheduledReservationAdminHtml($updatedRes, $oldDate, $oldTime);
                sendThrowHouseMail($adminTarget, "🕒 Pakeistas rezervacijos laikas [{$updatedRes['id']}]: {$updatedRes['name']} ($newDate $newTime)", $rescheduleAdminHtml);

                $mailNotice = $sent ? " Pranešimas apie naują laiką išsiųstas klientui ({$updatedRes['email']})." : "";
            }
        }

        $_SESSION['admin_flash'] = "Rezervacija ($editId) sėkmingai atnaujinta!$mailNotice";
        header('Location: admin.php?tab=' . urlencode($redirectTab) . ($redirectDate ? '&date=' . urlencode($redirectDate) : ''));
        exit;
    }

    // 9. Išsaugoti visus svetainės nustatymus (TVS / CMS)
    if (isset($_POST['action']) && $_POST['action'] === 'save_site_settings') {
        $settings = loadSettingsData($settingsFile, $settingsDbFile);

        // Akcija (Promo)
        $settings['promo']['enabled'] = !empty($_POST['promo_enabled']);
        $settings['promo']['discount'] = floatval($_POST['promo_discount'] ?? 5);
        $settings['promo']['title'] = trim($_POST['promo_title'] ?? '🔥 ŽAIBIŠKA AKCIJA: -5 € VISOMS REZERVACIJOMS IR KUPONAMS!');
        $settings['promo']['subtitle'] = trim($_POST['promo_subtitle'] ?? 'Šiuo metu atliekamoms rezervacijoms ir dovanų kuponams nuolaida pritaikoma automatiškai.');
        $settings['promo']['end_time'] = trim($_POST['promo_end_time'] ?? date('Y-m-d\TH:i:s', strtotime('+48 hours')));
        $settings['promo']['apply_to_coupons'] = !empty($_POST['promo_apply_to_coupons']);

        // Baneris
        $settings['banner']['enabled'] = !empty($_POST['banner_enabled']);
        $settings['banner']['text'] = trim($_POST['banner_text'] ?? '');
        $settings['banner']['btn_text'] = trim($_POST['banner_btn_text'] ?? '');
        $settings['banner']['btn_link'] = trim($_POST['banner_btn_link'] ?? '#rezervacija');
        $settings['banner']['bg_color'] = trim($_POST['banner_bg_color'] ?? '#b8141b');
        $settings['banner']['text_color'] = trim($_POST['banner_text_color'] ?? '#08050e');

        // Kainos
        $settings['prices']['rage_price'] = intval($_POST['p_rage_price'] ?? 30);
        $settings['prices']['axe_price'] = intval($_POST['p_axe_price'] ?? 30);
        $settings['prices']['combo_price'] = intval($_POST['p_combo_price'] ?? 50);
        $settings['prices']['extra_dish_price'] = floatval($_POST['p_extra_dish_price'] ?? 0.60);
        $settings['prices']['pricing_subtitle'] = trim($_POST['p_pricing_subtitle'] ?? '');

        // Darbo laikas
        $settings['hours']['workdays'] = trim($_POST['h_workdays'] ?? 'I–IV: Nedirbame');
        $settings['hours']['friday'] = trim($_POST['h_friday'] ?? '09:00 - 24:00');
        $settings['hours']['saturday'] = trim($_POST['h_saturday'] ?? '09:00 - 24:00');
        $settings['hours']['sunday'] = trim($_POST['h_sunday'] ?? '09:00 - 20:00');
        $settings['hours']['note'] = trim($_POST['h_note'] ?? '');

        // Savaitės dienų grafikas (Pirmadienis..Sekmadienis)
        if (!isset($settings['schedule'])) {
            $settings['schedule'] = ['days' => [], 'custom_dates' => []];
        }
        $dayNames = [
            '1' => 'Pirmadienis',
            '2' => 'Antradienis',
            '3' => 'Trečiadienis',
            '4' => 'Ketvirtadienis',
            '5' => 'Penktadienis',
            '6' => 'Šeštadienis',
            '0' => 'Sekmadienis'
        ];
        foreach ($dayNames as $dKey => $dName) {
            $startVal = max(0, min(23, intval($_POST['sched_start_' . $dKey] ?? 16)));
            $endVal = max($startVal + 1, min(24, intval($_POST['sched_end_' . $dKey] ?? 22)));
            $enVal = !empty($_POST['sched_enabled_' . $dKey]);
            $settings['schedule']['days'][$dKey] = [
                'name' => $dName,
                'enabled' => $enVal,
                'start' => $startVal,
                'end' => $endVal
            ];
        }

        // Šalinti konkrečios datos išimtį jei nurodyta
        if (!empty($_POST['del_custom_date'])) {
            $delDate = trim($_POST['del_custom_date']);
            if (isset($settings['schedule']['custom_dates'][$delDate])) {
                unset($settings['schedule']['custom_dates'][$delDate]);
            }
        }

        // Kontaktai
        $settings['contacts']['phone'] = trim($_POST['c_phone'] ?? '');
        $settings['contacts']['phone_raw'] = preg_replace('/[^0-9+]/', '', $settings['contacts']['phone']);
        $settings['contacts']['email'] = trim($_POST['c_email'] ?? '');
        $settings['contacts']['address'] = trim($_POST['c_address'] ?? '');
        $settings['contacts']['google_maps_url'] = trim($_POST['c_google_maps_url'] ?? '');
        $settings['contacts']['waze_url'] = trim($_POST['c_waze_url'] ?? '');
        $settings['contacts']['instagram_url'] = trim($_POST['c_instagram_url'] ?? '');
        $settings['contacts']['facebook_url'] = trim($_POST['c_facebook_url'] ?? '');
        $settings['contacts']['tiktok_url'] = trim($_POST['c_tiktok_url'] ?? '');

        // D.U.K.
        if (isset($_POST['faq_q']) && is_array($_POST['faq_q'])) {
            $faqArr = [];
            foreach ($_POST['faq_q'] as $idx => $q) {
                $qClean = trim($q);
                $aClean = trim($_POST['faq_a'][$idx] ?? '');
                if ($qClean !== '' && $aClean !== '') {
                    $faqArr[] = ['q' => $qClean, 'a' => $aClean];
                }
            }
            if (!empty($faqArr)) {
                $settings['faq'] = $faqArr;
            }
        }

        saveSettingsData($settingsFile, $settingsDbFile, $settings);
        $_SESSION['admin_flash'] = "Svetainės nustatymai sėkmingai išsaugoti ir atnaujinti gyvai!";
        header('Location: admin.php?tab=nustatymai');
        exit;
    }

    // 10. Išsaugoti el. pašto (SMTP) nustatymus
    if (isset($_POST['action']) && $_POST['action'] === 'save_email_settings') {
        require_once __DIR__ . '/email_helper.php';
        $cfg = loadEmailConfig();
        $cfg['smtp_enabled'] = !empty($_POST['smtp_enabled']);
        $cfg['smtp_host'] = trim($_POST['smtp_host'] ?? 'smtp.gmail.com');
        $cfg['smtp_port'] = intval($_POST['smtp_port'] ?? 465);
        $cfg['smtp_user'] = trim($_POST['smtp_user'] ?? 'throwhousee@gmail.com');
        if (isset($_POST['smtp_pass']) && trim($_POST['smtp_pass']) !== '') {
            $cfg['smtp_pass'] = trim($_POST['smtp_pass']);
        }
        $cfg['admin_email'] = trim($_POST['admin_email'] ?? 'info@throwhouse.lt');
        saveEmailConfig($cfg);
        $_SESSION['admin_flash'] = "El. pašto (SMTP) nustatymai sėkmingai išsaugoti!";
        header('Location: admin.php?tab=email');
        exit;
    }

    // 10.5. Išsaugoti OPAY mokėjimų nustatymus
    if (isset($_POST['action']) && $_POST['action'] === 'save_opay_settings') {
        require_once __DIR__ . '/opay_helper.php';
        $cfg = loadOpayConfig();
        $cfg['opay_enabled'] = !empty($_POST['opay_enabled']);
        $cfg['sandbox'] = !empty($_POST['sandbox']);
        $cfg['website_id'] = trim($_POST['website_id'] ?? '');
        if (isset($_POST['signature_password']) && trim($_POST['signature_password']) !== '') {
            $cfg['signature_password'] = trim($_POST['signature_password']);
        }
        saveOpayConfig($cfg);
        $_SESSION['admin_flash'] = "OPAY mokėjimų vartų nustatymai sėkmingai išsaugoti!";
        header('Location: admin.php?tab=opay');
        exit;
    }

    // 11. Išsiųsti bandomąjį el. laišką
    if (isset($_POST['action']) && $_POST['action'] === 'send_test_email') {
        require_once __DIR__ . '/email_helper.php';
        $cfg = loadEmailConfig();
        $targetEmail = trim($_POST['test_email'] ?? $cfg['admin_email'] ?? 'info@throwhouse.lt');

        $testHtml = '<!DOCTYPE html><html><body style="font-family:Arial,sans-serif; background:#0b0f19; padding:20px; color:#fff;">
          <div style="max-width:550px; margin:0 auto; background:#18102a; border:2px solid #b8141b; border-radius:12px; padding:25px; text-align:center;">
            <h1 style="color:#b8141b; margin:0 0 10px 0;">THROW HOUSE ŠIAULIAI</h1>
            <p style="font-size:16px; color:#4ade80; font-weight:bold;">✓ El. pašto sistema veikia sėkmingai!</p>
            <p style="color:#e2e8f0; font-size:14px; line-height:1.5;">
              Šis laiškas patvirtina, kad Jūsų serverio el. pašto siuntimas yra pilnai sukonfigūruotas. Klientai ir Jūs gausite visus reprezentatyvius laiškus.
            </p>
            <div style="background:rgba(255,255,255,0.05); padding:12px; border-radius:8px; margin-top:15px; font-size:13px; color:#94a3b8;">
              Išsiuntimo laikas: ' . date('Y-m-d H:i:s') . '<br>
              Gavėjas: ' . htmlspecialchars($targetEmail) . '
            </div>
          </div>
        </body></html>';

        if (!empty($cfg['smtp_enabled']) && !empty($cfg['smtp_pass'])) {
            $smtpRes = sendSmtpMail(
                $cfg['smtp_host'],
                $cfg['smtp_port'],
                $cfg['smtp_user'],
                $cfg['smtp_pass'],
                $targetEmail,
                "Bandomasis laiškas iš ThrowHouse Šiauliai (" . date('H:i:s') . ")",
                $testHtml,
                'ThrowHouse Šiauliai',
                $cfg['admin_email']
            );
            if ($smtpRes['success']) {
                $_SESSION['admin_flash'] = "✓ SĖKMĖ: Bandomasis laiškas sėkmingai išsiųstas per SMTP į $targetEmail! Patikrinkite pašto dėžutę.";
            } else {
                $_SESSION['admin_flash_error'] = "⚠️ SMTP KLAIDA: " . ($smtpRes['error'] ?? 'Nepavyko išsiųsti');
            }
        } else {
            $sent = sendThrowHouseMail($targetEmail, "Bandomasis laiškas iš ThrowHouse Šiauliai (" . date('H:i:s') . ")", $testHtml);
            if ($sent) {
                $_SESSION['admin_flash'] = "Bandomasis laiškas išsiųstas per standartinį PHP mail() į $targetEmail. (Rekomenduojama įvesti SMTP slaptažodį 100% garantijai į Inbox).";
            } else {
                $_SESSION['admin_flash_error'] = "⚠️ PHP mail() nepavyko. Įveskite Gmail programos slaptažodį žemiau esančioje formoje.";
            }
        }

        header('Location: admin.php?tab=email');
        exit;
    }

    // 11a. Išsiųsti abu oficialius šablonus (Patvirtinimas + Google atsiliepimas) į nurodytą paštą
    if (isset($_POST['action']) && $_POST['action'] === 'send_sample_templates') {
        require_once __DIR__ . '/email_helper.php';
        $targetEmail = trim($_POST['sample_target_email'] ?? 'adrijus.cepulis@gmail.com');
        if (!filter_var($targetEmail, FILTER_VALIDATE_EMAIL)) {
            $_SESSION['admin_flash_error'] = "Neteisingas el. pašto adresas: $targetEmail";
            header('Location: admin.php?tab=email');
            exit;
        }

        $sampleRes = [
            'id' => 'TH-TEST' . rand(100, 999),
            'name' => 'Adrijus Čepulis',
            'phone' => '+370 600 00000',
            'email' => $targetEmail,
            'activity' => 'KOMBO paketas (Kirviai + Pykčio kambarys)',
            'lane' => 'Takelis 1',
            'count' => 2,
            'date' => date('Y-m-d', strtotime('+1 day')),
            'time' => '18:00 - 20:00',
            'price' => '45 €',
            'payment' => 'Apmokėta internetu (OPAY)',
            'status' => 'Patvirtinta'
        ];

        // 1. Patvirtinimo laiškas
        $confHtml = renderNewReservationClientHtml($sampleRes);
        $confSub = "Rezervacijos patvirtinimas [{$sampleRes['id']}] – ThrowHouse Šiauliai";
        $confSent = sendThrowHouseMail($targetEmail, $confSub, $confHtml, 'info@throwhouse.lt', 'ThrowHouse Šiauliai');

        // 2. Google atsiliepimo kvietimas
        $revHtml = renderReviewRequestEmailHtml($sampleRes);
        $revSub = "Ačiū, kad apsilankėte ThrowHouse Šiauliai! 🔥 Kaip sekėsi?";
        $revSent = sendThrowHouseMail($targetEmail, $revSub, $revHtml, 'info@throwhouse.lt', 'ThrowHouse Šiauliai');

        if ($confSent && $revSent) {
            $_SESSION['admin_flash'] = "✓ SĖKMĖ: Abu oficialūs ThrowHouse el. laiškai (Patvirtinimas ir Google atsiliepimo kvietimas) sėkmingai išsiųsti į $targetEmail!";
        } elseif ($confSent || $revSent) {
            $_SESSION['admin_flash'] = "Vienas iš laiškų išsiųstas sėkmingai į $targetEmail, antrasis susidūrė su kliūtimi. Patikrinkite el. pašto nustatymus žemiau.";
        } else {
            $_SESSION['admin_flash_error'] = "Nepavyko išsiųsti laiškų į $targetEmail. Patikrinkite SMTP nustatymus (Gmail slaptažodį) žemiau.";
        }

        header('Location: admin.php?tab=email');
        exit;
    }

    // =====================================================================
    // BARO IR UŽKANDŽIŲ VEIKSMAI (POST)
    // =====================================================================

    // 1. Keisti baro užsakymo statusą (pvz., Atiduota, Atšaukta)
    if (isset($_POST['action']) && $_POST['action'] === 'update_bar_order_status') {
        $orderNr = trim($_POST['order_nr'] ?? '');
        $newStatus = trim($_POST['new_status'] ?? 'Atiduota');
        $bOrders = loadBarOrders();
        foreach ($bOrders as &$bo) {
            if (($bo['order_nr'] ?? '') === $orderNr) {
                $bo['status'] = $newStatus;
                if ($newStatus === 'Atiduota') {
                    $bo['delivered_at'] = date('Y-m-d H:i:s');
                }
                break;
            }
        }
        unset($bo);
        saveBarOrders($bOrders);
        $_SESSION['admin_flash'] = "Baro užsakymo ($orderNr) statusas pakeistas į: $newStatus.";
        header('Location: admin.php?tab=baras');
        exit;
    }

    // 2. Ištrinti baro užsakymą
    if (isset($_POST['action']) && $_POST['action'] === 'delete_bar_order') {
        $orderNr = trim($_POST['order_nr'] ?? '');
        $bOrders = loadBarOrders();
        $bOrders = array_values(array_filter($bOrders, fn($bo) => ($bo['order_nr'] ?? '') !== $orderNr));
        saveBarOrders($bOrders);
        $_SESSION['admin_flash'] = "Baro užsakymas $orderNr sėkmingai ištrintas.";
        header('Location: admin.php?tab=baras');
        exit;
    }

    // 3. Pridėti naują baro prekę
    if (isset($_POST['action']) && $_POST['action'] === 'add_bar_product') {
        $name = trim($_POST['prod_name'] ?? '');
        $cat = trim($_POST['prod_category'] ?? 'Gėrimai');
        $price = (float)str_replace(',', '.', trim($_POST['prod_price'] ?? '0'));
        $icon = trim($_POST['prod_icon'] ?? '🥤');
        $uploadedImg = handleBarProductImageUpload($_FILES['prod_image'] ?? null);

        if ($name !== '' && $price > 0) {
            $bProds = loadBarProducts();
            $newId = 'p_' . time() . '_' . rand(100, 999);
            $bProds[] = [
                'id'       => $newId,
                'name'     => $name,
                'category' => $cat,
                'price'    => round($price, 2),
                'icon'     => $icon ?: '🥤',
                'image'    => $uploadedImg ?: '',
                'active'   => true
            ];
            saveBarProducts($bProds);
            $_SESSION['admin_flash'] = "Nauja prekė „{$name}“ sėkmingai pridėta į baro meniu!";
        } else {
            $_SESSION['admin_flash_error'] = "Prašome nurodyti teisingą prekės pavadinimą ir kainą.";
        }
        header('Location: admin.php?tab=baras_prekes');
        exit;
    }

    // 4. Perjungti prekės būseną (yra / išparduota)
    if (isset($_POST['action']) && $_POST['action'] === 'toggle_bar_product') {
        $prodId = trim($_POST['prod_id'] ?? '');
        $bProds = loadBarProducts();
        foreach ($bProds as &$bp) {
            if (($bp['id'] ?? '') === $prodId) {
                $bp['active'] = empty($bp['active']);
                break;
            }
        }
        unset($bp);
        saveBarProducts($bProds);
        $_SESSION['admin_flash'] = "Prekės būsena atnaujinta.";
        header('Location: admin.php?tab=baras_prekes');
        exit;
    }

    // 5. Redaguoti prekės duomenis (pvz., kainą)
    if (isset($_POST['action']) && $_POST['action'] === 'edit_bar_product') {
        $prodId = trim($_POST['prod_id'] ?? '');
        $name = trim($_POST['prod_name'] ?? '');
        $cat = trim($_POST['prod_category'] ?? 'Gėrimai');
        $price = (float)str_replace(',', '.', trim($_POST['prod_price'] ?? '0'));
        $icon = trim($_POST['prod_icon'] ?? '🥤');
        $uploadedImg = handleBarProductImageUpload($_FILES['prod_image'] ?? null);

        $bProds = loadBarProducts();
        foreach ($bProds as &$bp) {
            if (($bp['id'] ?? '') === $prodId) {
                if ($name !== '') $bp['name'] = $name;
                if ($cat !== '') $bp['category'] = $cat;
                if ($price > 0) $bp['price'] = round($price, 2);
                if ($icon !== '') $bp['icon'] = $icon;
                if ($uploadedImg) $bp['image'] = $uploadedImg;
                break;
            }
        }
        unset($bp);
        saveBarProducts($bProds);
        $_SESSION['admin_flash'] = "Prekės informacija atnaujinta.";
        header('Location: admin.php?tab=baras_prekes');
        exit;
    }

    // 5b. Greitas prekės nuotraukos įkėlimas arba pašalinimas
    if (isset($_POST['action']) && $_POST['action'] === 'upload_bar_product_image') {
        $prodId = trim($_POST['prod_id'] ?? '');
        $remove = !empty($_POST['remove_image']);
        $uploadedImg = handleBarProductImageUpload($_FILES['prod_image'] ?? null);

        $bProds = loadBarProducts();
        $found = false;
        foreach ($bProds as &$bp) {
            if (($bp['id'] ?? '') === $prodId) {
                if ($remove) {
                    $bp['image'] = '';
                    $found = true;
                    $_SESSION['admin_flash'] = "Prekės nuotrauka pašalinta.";
                } elseif ($uploadedImg) {
                    $bp['image'] = $uploadedImg;
                    $found = true;
                    $_SESSION['admin_flash'] = "Prekės nuotrauka sėkmingai atnaujinta!";
                }
                break;
            }
        }
        unset($bp);

        if ($found) {
            saveBarProducts($bProds);
        } else {
            $_SESSION['admin_flash_error'] = "Nepavyko įkelti nuotraukos (leistini JPG, PNG, WEBP formatai iki 8MB).";
        }
        header('Location: admin.php?tab=baras_prekes');
        exit;
    }

    // 6. Ištrinti prekę iš baro meniu
    if (isset($_POST['action']) && $_POST['action'] === 'delete_bar_product') {
        $prodId = trim($_POST['prod_id'] ?? '');
        $bProds = loadBarProducts();
        $bProds = array_values(array_filter($bProds, fn($bp) => ($bp['id'] ?? '') !== $prodId));
        saveBarProducts($bProds);
        $_SESSION['admin_flash'] = "Prekė pašalinta iš baro meniu.";
        header('Location: admin.php?tab=baras_prekes');
        exit;
    }
}

$adminSiteSettings = loadSettingsData($settingsFile, $settingsDbFile);
$adminPromoActive = !empty($adminSiteSettings['promo']['enabled']) && (strtotime($adminSiteSettings['promo']['end_time'] ?? '') > time());
$adminPromoDiscount = $adminPromoActive ? floatval($adminSiteSettings['promo']['discount'] ?? 5) : 0;
?>
<!DOCTYPE html>
<html lang="lt">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>ThrowHouse Šiauliai | Valdymo Pultas</title>
  <meta name="theme-color" content="#0c0a09">
  <link rel="icon" type="image/png" sizes="48x48" href="/favicon-48x48.png">
  <link rel="icon" type="image/png" sizes="192x192" href="/favicon-192x192.png">
  <link rel="shortcut icon" href="/favicon.ico">
  <link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Oswald:wght@500;600;700;800&family=Space+Grotesk:wght@500;600;700&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
  <style>
    :root {
      --bg: #0c0a09;
      --surface: #14110e;
      --surface-2: #1c1713;
      --border: rgba(184, 20, 27, 0.25);
      --accent: #b8141b;
      --accent-hover: #d31b23;
      --text: #fdfaf6;
      --muted: #94a3b8;
      --danger: #ef4444;
      --success: #10b981;
    }

    * { box-sizing: border-box; margin: 0; padding: 0; }
    body {
      background-color: var(--bg);
      color: var(--text);
      font-family: 'Plus Jakarta Sans', sans-serif;
      line-height: 1.5;
      padding: 1.5rem;
    }

    .container { max-width: 1400px; margin: 0 auto; }

    /* PRISIJUNGIMAS */
    .login-box {
      max-width: 400px;
      margin: 8rem auto;
      background: var(--surface);
      border: 1px solid var(--border);
      border-radius: 16px;
      padding: 2.5rem;
      text-align: center;
      box-shadow: 0 20px 40px rgba(0,0,0,0.5);
    }
    .login-box h2 { font-family: 'Outfit', sans-serif; font-size: 1.6rem; margin-bottom: 0.5rem; }
    .login-box p { color: var(--muted); font-size: 0.9rem; margin-bottom: 1.5rem; }

    .form-input {
      width: 100%;
      background: rgba(0,0,0,0.3);
      border: 1px solid var(--border);
      padding: 0.75rem 1rem;
      border-radius: 8px;
      color: #fff;
      font-size: 0.95rem;
      margin-bottom: 1rem;
    }
    .form-input:focus { outline: none; border-color: var(--accent); }

    .btn {
      display: inline-flex;
      align-items: center;
      gap: 0.5rem;
      padding: 0.65rem 1.25rem;
      border-radius: 8px;
      font-weight: 700;
      font-size: 0.9rem;
      cursor: pointer;
      border: none;
      transition: all 0.2s;
      text-decoration: none;
    }
    .btn-primary { background: var(--accent); color: #fff; font-weight: 700; }
    .btn-primary:hover { background: var(--accent-hover); }
    .btn-danger { background: rgba(239, 68, 68, 0.2); color: #f87171; border: 1px solid rgba(239,68,68,0.4); }
    .btn-danger:hover { background: var(--danger); color: #fff; }
    .btn-success { background: rgba(16, 185, 129, 0.2); color: #34d399; border: 1px solid rgba(16,185,129,0.4); }
    .btn-secondary { background: rgba(255,255,255,0.08); color: #fff; }

    /* HEADER */
    .header {
      display: flex;
      justify-content: space-between;
      align-items: center;
      border-bottom: 1px solid var(--border);
      padding-bottom: 1.25rem;
      margin-bottom: 2rem;
    }
    .brand {
      font-family: 'Outfit', sans-serif;
      font-size: 1.5rem;
      font-weight: 900;
      letter-spacing: -0.02em;
    }
    .brand span { color: var(--accent); }

    /* STATISTIKOS KORTELĖS */
    .stats-grid {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
      gap: 1.25rem;
      margin-bottom: 2rem;
    }
    .stat-card {
      background: var(--surface);
      border: 1px solid var(--border);
      border-radius: 12px;
      padding: 1.25rem;
    }
    .stat-label { color: var(--muted); font-size: 0.85rem; font-weight: 600; margin-bottom: 0.35rem; }
    .stat-value { font-family: 'Outfit', sans-serif; font-size: 1.8rem; font-weight: 800; color: #fff; }

    /* TABS */
    .nav-tabs {
      display: flex;
      flex-wrap: wrap;
      gap: 0.75rem;
      margin-bottom: 1.5rem;
      border-bottom: 1px solid var(--border);
      padding-bottom: 0.75rem;
    }
    .tab-btn {
      padding: 0.6rem 1.25rem;
      border-radius: 8px;
      background: transparent;
      color: var(--muted);
      font-weight: 700;
      font-size: 0.95rem;
      text-decoration: none;
      transition: all 0.2s;
    }
    .tab-btn:hover { color: #fff; background: rgba(255,255,255,0.04); }
    .tab-btn.active { background: rgba(184, 20, 27, 0.18); color: var(--accent); border: 1px solid rgba(184, 20, 27, 0.4); }

    /* LENTELĖS */
    .table-card {
      background: var(--surface);
      border: 1px solid var(--border);
      border-radius: 14px;
      overflow: hidden;
    }
    .table-head {
      padding: 1.25rem 1.5rem;
      border-bottom: 1px solid var(--border);
      display: flex;
      justify-content: space-between;
      align-items: center;
    }
    .table-head h3 { font-family: 'Outfit', sans-serif; font-size: 1.2rem; }
    table { width: 100%; border-collapse: collapse; text-align: left; font-size: 0.9rem; }
    th { padding: 0.9rem 1.25rem; background: rgba(255,255,255,0.02); color: var(--muted); font-weight: 600; border-bottom: 1px solid var(--border); }
    td { padding: 1rem 1.25rem; border-bottom: 1px solid var(--border); }
    tr:last-child td { border-bottom: none; }
    tr:hover td { background: rgba(255,255,255,0.02); }

    .badge {
      display: inline-block;
      padding: 0.25rem 0.65rem;
      border-radius: 20px;
      font-size: 0.75rem;
      font-weight: 700;
    }
    .badge-success { background: rgba(34,197,94,0.15); color: #4ade80; border: 1px solid rgba(34,197,94,0.3); }
    .badge-pending { background: rgba(184,20,27,0.15); color: #fbbf24; border: 1px solid rgba(184,20,27,0.3); }
    .badge-canceled { background: rgba(239,68,68,0.15); color: #f87171; border: 1px solid rgba(239,68,68,0.3); }
    .badge-opay { background: rgba(59,130,246,0.15); color: #60a5fa; border: 1px solid rgba(59,130,246,0.3); }

    @keyframes pulse {
      0%, 100% { opacity: 1; transform: scale(1); }
      50% { opacity: 0.65; transform: scale(1.05); }
    }

    /* ============================================================ */
    /* REALUS INTERAKTYVUS KALENDORIUS */
    /* ============================================================ */
    .cal-layout {
      display: grid;
      grid-template-columns: 1.15fr 1fr;
      gap: 1.5rem;
      align-items: flex-start;
    }
    .cal-month-box {
      background: var(--surface);
      border: 1px solid var(--border);
      border-radius: 14px;
      padding: 1.5rem;
    }
    .cal-header-controls {
      display: flex;
      justify-content: space-between;
      align-items: center;
      margin-bottom: 1.25rem;
    }
    .cal-header-title {
      font-family: 'Outfit', sans-serif;
      font-size: 1.3rem;
      font-weight: 800;
      color: #fff;
    }
    .cal-nav-btn {
      background: rgba(255,255,255,0.06);
      border: 1px solid var(--border);
      color: #fff;
      padding: 0.4rem 0.8rem;
      border-radius: 8px;
      cursor: pointer;
      font-weight: 700;
      font-size: 0.9rem;
      transition: all 0.2s;
    }
    .cal-nav-btn:hover {
      background: var(--accent);
      color: #000;
      border-color: var(--accent);
    }
    .cal-grid-head {
      display: grid;
      grid-template-columns: repeat(7, 1fr);
      text-align: center;
      font-size: 0.8rem;
      font-weight: 700;
      color: var(--muted);
      margin-bottom: 0.5rem;
      padding-bottom: 0.5rem;
      border-bottom: 1px solid var(--border);
    }
    .cal-grid-days {
      display: grid;
      grid-template-columns: repeat(7, 1fr);
      gap: 6px;
    }
    .cal-day-cell {
      min-height: 78px;
      padding: 6px;
      display: flex;
      flex-direction: column;
      align-items: flex-start;
      justify-content: flex-start;
      background: rgba(255,255,255,0.02);
      border: 1px solid var(--border);
      border-radius: 8px;
      cursor: pointer;
      font-size: 0.85rem;
      position: relative;
      transition: all 0.2s;
    }
    .cal-day-cell:hover {
      border-color: var(--accent);
      background: rgba(184, 20, 27, 0.1);
    }
    .cal-day-cell.active {
      border-color: var(--accent);
      background: rgba(184, 20, 27, 0.18);
      box-shadow: 0 0 12px rgba(184, 20, 27, 0.3);
    }
    .cal-day-cell.today {
      border-color: #3b82f6;
    }
    .cal-day-cell.today .cal-day-num {
      color: #60a5fa;
      font-weight: 800;
    }
    .cal-day-cell.other-month {
      opacity: 0.25;
      cursor: default;
    }
    .cal-day-num {
      font-weight: 700;
      margin-bottom: 4px;
    }
    .cal-day-badges {
      display: flex;
      flex-direction: column;
      gap: 2px;
      width: 100%;
    }
    .cal-badge-pill {
      font-size: 0.68rem;
      padding: 1px 4px;
      border-radius: 4px;
      font-weight: 700;
      white-space: nowrap;
      overflow: hidden;
      text-overflow: ellipsis;
      text-align: center;
      display: block;
    }
    .pill-rage { background: rgba(239, 68, 68, 0.2); color: #fca5a5; border: 1px solid rgba(239, 68, 68, 0.4); }
    .pill-axe { background: rgba(59, 130, 246, 0.2); color: #93c5fd; border: 1px solid rgba(59, 130, 246, 0.4); }
    .pill-kombo { background: rgba(168, 85, 247, 0.2); color: #d8b4fe; border: 1px solid rgba(168, 85, 247, 0.4); }
    .pill-total { background: rgba(184, 20, 27, 0.25); color: var(--accent); font-weight: 800; }

    /* DEŠINYSIS DIENOS SKYDELIS */
    .day-schedule-card {
      background: var(--surface);
      border: 1px solid var(--border);
      border-radius: 14px;
      padding: 1.5rem;
    }
    .schedule-header {
      border-bottom: 1px solid var(--border);
      padding-bottom: 1rem;
      margin-bottom: 1.25rem;
      display: flex;
      justify-content: space-between;
      align-items: center;
    }

    /* VALANDŲ STATUSO LENTELĖ */
    .hourly-grid {
      display: flex;
      flex-direction: column;
      gap: 8px;
      margin-bottom: 1.5rem;
      max-height: 380px;
      overflow-y: auto;
      padding-right: 4px;
    }
    .hour-row {
      display: grid;
      grid-template-columns: 75px 1.15fr 1.15fr auto;
      gap: 8px;
      padding: 8px 10px;
      background: rgba(255,255,255,0.02);
      border: 1px solid var(--border);
      border-radius: 8px;
      align-items: center;
      font-size: 0.85rem;
    }
    .hour-time { font-family: 'Outfit', sans-serif; font-weight: 800; color: var(--accent); }
    .slot-status {
      padding: 4px 8px;
      border-radius: 6px;
      font-size: 0.78rem;
      font-weight: 600;
      white-space: nowrap;
      overflow: hidden;
      text-overflow: ellipsis;
    }
    .status-free { background: rgba(16, 185, 129, 0.1); color: #34d399; border: 1px solid rgba(16, 185, 129, 0.3); }
    .status-booked { background: rgba(239, 68, 68, 0.15); color: #fca5a5; border: 1px solid rgba(239, 68, 68, 0.3); }

    /* REZERVACIJŲ KORTELĖS */
    .res-card-item {
      background: rgba(255,255,255,0.02);
      border: 1px solid var(--border);
      border-radius: 10px;
      padding: 1rem;
      margin-bottom: 0.75rem;
    }
    .res-card-top {
      display: flex;
      justify-content: space-between;
      align-items: flex-start;
      margin-bottom: 0.5rem;
    }

    /* MODAL */
    .modal-overlay {
      display: none;
      position: fixed;
      top: 0; left: 0; right: 0; bottom: 0;
      background: rgba(0,0,0,0.8);
      z-index: 1000;
      align-items: center;
      justify-content: center;
      padding: 1rem;
    }
    .modal-box {
      background: var(--surface);
      border: 1px solid var(--border);
      border-radius: 16px;
      padding: 2rem;
      max-width: 500px;
      width: 100%;
      box-shadow: 0 25px 50px rgba(0,0,0,0.5);
    }

    @media (max-width: 1024px) {
      .cal-layout { grid-template-columns: 1fr; }
    }
  </style>
</head>
<body>

<?php if (empty($_SESSION['admin_logged'])): ?>
  <!-- PRISIJUNGIMO FORMA -->
  <div class="login-box">
    <div style="font-size: 2.5rem; margin-bottom: 0.5rem;">🔒</div>
    <h2>ThrowHouse Šiauliai</h2>
    <p>Administratoriaus prisijungimas</p>
    <?php if (!empty($login_error)): ?>
      <div style="color: #f87171; background: rgba(239,68,68,0.1); padding: 0.5rem; border-radius: 6px; margin-bottom: 1rem; font-size: 0.85rem;">
        <?= $login_error ?>
      </div>
    <?php endif; ?>
    <form method="POST">
      <input type="password" name="login_pass" class="form-input" placeholder="Įveskite slaptažodį..." required autofocus>
      <button type="submit" class="btn btn-primary" style="width: 100%; justify-content: center; padding: 0.8rem;">Prisijungti</button>
    </form>
  </div>

<?php else: 
  // Atskiriame tikras klientų rezervacijas nuo administratoriaus uždarytų laikų (nedirbame)
  $clientReservations = array_values(array_filter($reservations, fn($r) => !isReservationBlock($r)));
  $closedBlocks = array_values(array_filter($reservations, fn($r) => isReservationBlock($r)));

  $totalRes = count($clientReservations);
  $totalCoupons = count($coupons);
  $activeCoupons = count(array_filter($coupons, fn($c) => ($c['status'] ?? '') === 'Aktyvus'));
  
  $totalIncome = 0;
  foreach ($clientReservations as $r) {
    if (($r['status'] ?? '') !== 'Atšaukta') {
      $totalIncome += intval(preg_replace('/[^0-9]/', '', $r['price'] ?? '0'));
    }
  }

  $currentTab = $_GET['tab'] ?? 'kalendorius';
  $initialSelectedDate = $_GET['date'] ?? date('Y-m-d');

  // Baro & Užkandžių duomenys
  $barOrders = loadBarOrders();
  $barProducts = loadBarProducts();
  $activeBarOrdersCount = count(array_filter($barOrders, fn($o) => ($o['status'] ?? '') === 'Apmokėta'));
  $totalBarOrdersCount = count($barOrders);
  $totalBarIncome = 0;
  foreach ($barOrders as $bo) {
    if (in_array($bo['status'] ?? '', ['Apmokėta', 'Atiduota'])) {
      $totalBarIncome += ($bo['total_cents'] ?? 0) / 100;
    }
  }

  require_once __DIR__ . '/email_helper.php';
  $emailCfg = loadEmailConfig();
  require_once __DIR__ . '/opay_helper.php';
  $opayCfg = loadOpayConfig();
  $opayLogFile = __DIR__ . '/opay_log.txt';
  $opayLogLines = file_exists($opayLogFile) ? array_slice(array_reverse(file($opayLogFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)), 0, 30) : [];
?>
  <!-- ADMIN NAVIGACIJA -->
  <header class="header">
    <div class="brand">THROW<span>HOUSE</span> <span style="font-size: 0.8rem; font-weight: 600; color: var(--muted); margin-left: 0.5rem;">VALDYMO PULTAS</span></div>
    <div style="display: flex; gap: 1rem; align-items: center;">
      <a href="index.html" target="_blank" style="color: var(--muted); font-size: 0.85rem; text-decoration: none;">🌐 Eiti į svetainę ➔</a>
      <a href="admin.php?logout=1" class="btn btn-secondary" style="font-size: 0.8rem; padding: 0.4rem 0.8rem;">Atsijungti</a>
    </div>
  </header>

  <div class="container">
    <?php if (!empty($_SESSION['admin_flash'])): ?>
      <div style="background: rgba(34, 197, 94, 0.15); border: 1px solid #22c55e; color: #4ade80; padding: 0.85rem 1.25rem; border-radius: 10px; margin-bottom: 1.5rem; display: flex; align-items: center; justify-content: space-between; font-weight: 600; font-size: 0.95rem; box-shadow: 0 4px 15px rgba(0,0,0,0.2);">
        <div style="display:flex; align-items:center; gap:0.6rem;">
          <span style="font-size:1.2rem;">✅</span>
          <span><?= htmlspecialchars($_SESSION['admin_flash']) ?></span>
        </div>
        <button type="button" onclick="this.parentElement.remove()" style="background:none; border:none; color:#4ade80; font-size:1.2rem; cursor:pointer;">&times;</button>
      </div>
      <?php unset($_SESSION['admin_flash']); ?>
    <?php endif; ?>

    <?php if (!empty($_SESSION['admin_flash_error'])): ?>
      <div style="background: rgba(239, 68, 68, 0.15); border: 1px solid #ef4444; color: #f87171; padding: 0.85rem 1.25rem; border-radius: 10px; margin-bottom: 1.5rem; display: flex; align-items: center; justify-content: space-between; font-weight: 600; font-size: 0.95rem; box-shadow: 0 4px 15px rgba(0,0,0,0.2);">
        <div style="display:flex; align-items:center; gap:0.6rem;">
          <span style="font-size:1.2rem;">⚠️</span>
          <span><?= htmlspecialchars($_SESSION['admin_flash_error']) ?></span>
        </div>
        <button type="button" onclick="this.parentElement.remove()" style="background:none; border:none; color:#f87171; font-size:1.2rem; cursor:pointer;">&times;</button>
      </div>
      <?php unset($_SESSION['admin_flash_error']); ?>
    <?php endif; ?>
    
    <!-- STATISTIKA -->
    <div class="stats-grid">
      <div class="stat-card">
        <div class="stat-label">Klientų rezervacijos</div>
        <div class="stat-value"><?= $totalRes ?></div>
        <?php if (!empty($closedBlocks)): ?>
          <div style="font-size: 0.75rem; color: #f87171; margin-top: 4px;">🔒 Uždaryti laikai: <?= count($closedBlocks) ?> val. (nedirbame)</div>
        <?php endif; ?>
      </div>
      <div class="stat-card">
        <div class="stat-label">Bendra apyvarta (Rezervacijos)</div>
        <div class="stat-value" style="color: var(--accent);"><?= $totalIncome ?> €</div>
      </div>
      <div class="stat-card">
        <div class="stat-label">Aktyvūs dovanų kuponai</div>
        <div class="stat-value" style="color: #4ade80;"><?= $activeCoupons ?></div>
      </div>
      <div class="stat-card">
        <div class="stat-label">Baras (Apmokėta ruošti)</div>
        <div class="stat-value" style="color: <?= $activeBarOrdersCount > 0 ? '#4ade80' : '#fff' ?>;"><?= $activeBarOrdersCount ?></div>
        <div style="font-size: 0.75rem; color: var(--accent); margin-top: 4px;">Baro apyvarta: <?= number_format($totalBarIncome, 2) ?> €</div>
      </div>
    </div>

    <!-- SKILČIŲ MYGTUKAI -->
    <div class="nav-tabs">
      <a href="admin.php?tab=kalendorius" class="tab-btn <?= $currentTab === 'kalendorius' ? 'active' : '' ?>">📅 Rezervacijų kalendorius</a>
      <a href="admin.php?tab=rezervacijos" class="tab-btn <?= $currentTab === 'rezervacijos' ? 'active' : '' ?>">📋 Rezervacijų sąrašas (<?= $totalRes ?>)</a>
      <a href="admin.php?tab=kuponai" class="tab-btn <?= $currentTab === 'kuponai' ? 'active' : '' ?>">🎁 Dovanų kuponai (<?= $totalCoupons ?>)</a>
      <a href="admin.php?tab=baras" class="tab-btn <?= $currentTab === 'baras' ? 'active' : '' ?>">🍿 Baro užsakymai <?= $activeBarOrdersCount > 0 ? "<span class=\"badge badge-success\" style=\"margin-left:4px; animation: pulse 1.5s infinite;\">$activeBarOrdersCount</span>" : "" ?></a>
      <a href="admin.php?tab=baras_prekes" class="tab-btn <?= $currentTab === 'baras_prekes' ? 'active' : '' ?>">🥤 Prekių valdymas</a>
      <a href="admin.php?tab=nustatymai" class="tab-btn <?= $currentTab === 'nustatymai' ? 'active' : '' ?>">⚙️ Svetainės nustatymai (TVS)</a>
      <a href="admin.php?tab=email" class="tab-btn <?= $currentTab === 'email' ? 'active' : '' ?>">📧 El. paštas (SMTP)</a>
      <a href="admin.php?tab=opay" class="tab-btn <?= $currentTab === 'opay' ? 'active' : '' ?>">💳 OPAY Mokėjimai</a>
    </div>

    <!-- ======================================================= -->
    <!-- 1 TAB: INTERAKTYVUS KALENDORIUS SU UŽIMTUMO KONTROLE     -->
    <!-- ======================================================= -->
    <?php if ($currentTab === 'kalendorius'): ?>
      <div class="cal-layout">
        
        <!-- KAIRĖJE: MĖNESIO KALENDORIAUS TINKLELIS -->
        <div class="cal-month-box">
          <div class="cal-header-controls">
            <button class="cal-nav-btn" onclick="adminPrevMonth()">◄</button>
            <h3 class="cal-header-title" id="adminCalMonthLabel">Spalis 2026</h3>
            <button class="cal-nav-btn" onclick="adminNextMonth()">►</button>
            <button class="cal-nav-btn" onclick="adminGoToday()" style="background:rgba(184, 20, 27, 0.2); color:var(--accent);">Šiandien</button>
          </div>

          <div class="cal-grid-head">
            <div>Pr</div><div>An</div><div>Tr</div><div>Kt</div><div>Pn</div><div>Št</div><div>Sk</div>
          </div>

          <div class="cal-grid-days" id="adminCalGrid"></div>

          <!-- LEGENDA IR TALPA -->
          <div style="background: rgba(0,0,0,0.3); padding: 1rem; border-radius: 10px; border: 1px solid var(--border); margin-top: 1.5rem;">
            <div style="font-size: 0.85rem; font-weight: 700; color: #fff; margin-bottom: 0.4rem;">🏢 Talpos taisyklės:</div>
            <div style="font-size: 0.8rem; color: var(--muted); line-height: 1.6;">
              • <strong>Pykčio kambarys:</strong> 1 vieta (maks. 1 rezervacija / val.)<br>
              • <strong>Kirvių mėtymas:</strong> 2 takeliai (maks. 2 rezervacijos / val.)<br>
              • <strong>Darbo laikas:</strong> I–IV: 16–22 val. | V–VI: 09–24 val. | VII: 09–20 val.
            </div>
          </div>
        </div>

        <!-- DEŠINĖJE: PASIRINKTOS DIENOS GRAFIKAS IR VALANDOS -->
        <div class="day-schedule-card">
          <div class="schedule-header">
            <div>
              <h3 id="scheduleDateTitle" style="font-family: 'Outfit'; font-size: 1.25rem;">Pasirinkta diena</h3>
              <p id="scheduleDateSubtitle" style="color: var(--muted); font-size: 0.85rem;">Kraunama...</p>
            </div>
            <button class="btn btn-primary" onclick="openManualModal()" style="font-size: 0.8rem; padding: 0.4rem 0.8rem;">
              + Užsakymas telefonu
            </button>
          </div>

          <!-- ŠIOS DIENOS DARBO LAIKAS IR VALANDŲ KEITIMAS -->
          <div style="background: rgba(184, 20, 27, 0.07); border: 1.5px solid var(--accent); border-radius: 10px; padding: 0.85rem 1rem; margin-bottom: 1.25rem;">
            <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.65rem; margin-bottom: 0.65rem;">
              <div style="display: flex; align-items: center; gap: 0.45rem;">
                <span style="font-size: 1.15rem;">🕒</span>
                <div>
                  <strong style="color: #fff; font-size: 0.88rem;">Šios dienos darbo laikas:</strong>
                  <span id="dayHoursBadge" style="background: var(--accent); color: #fff; padding: 2px 7px; border-radius: 4px; font-weight: 800; font-size: 0.82rem; margin-left: 4px;">--:--</span>
                  <span id="dayHoursCustomBadge" style="display: none; background: rgba(59, 130, 246, 0.2); color: #60a5fa; border: 1px solid #3b82f6; font-size: 0.72rem; padding: 1px 6px; border-radius: 4px; margin-left: 4px;">Speciali išimtis</span>
                </div>
              </div>

              <!-- Mygtukas atstatyti į standartą jei yra išimtis -->
              <form method="POST" id="formResetHours" style="display: none;">
                <input type="hidden" name="action" value="reset_day_hours">
                <input type="hidden" name="target_date" id="resetTargetDate" value="<?= htmlspecialchars($initialSelectedDate) ?>">
                <button type="submit" class="btn btn-secondary" style="font-size: 0.72rem; padding: 0.25rem 0.6rem;" onclick="return confirm('Ar tikrai norite panaikinti šios dienos išimtį ir grąžinti standartinį savaitės laiką?')">
                  🔄 Grąžinti standartą
                </button>
              </form>
            </div>

            <!-- Formelė pakeisti darbo laiką -->
            <form method="POST" style="display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap; background: rgba(0,0,0,0.3); padding: 0.6rem 0.75rem; border-radius: 6px; border: 1px solid rgba(255,255,255,0.06);">
              <input type="hidden" name="action" value="save_day_hours">
              <input type="hidden" name="target_date" id="targetDateVal" value="<?= htmlspecialchars($initialSelectedDate) ?>">
              <input type="hidden" name="target_day_of_week" id="targetDowVal" value="<?= date('w', strtotime($initialSelectedDate)) ?>">

              <div style="display: flex; align-items: center; gap: 4px;">
                <span style="font-size: 0.78rem; color: var(--muted);">Nuo:</span>
                <select name="h_start" id="selHoursStart" class="form-input" onchange="syncDayHoursRange()" style="width: auto; padding: 0.25rem 0.5rem; font-size: 0.82rem; margin: 0;"></select>
              </div>

              <div style="display: flex; align-items: center; gap: 4px;">
                <span style="font-size: 0.78rem; color: var(--muted);">Iki:</span>
                <select name="h_end" id="selHoursEnd" class="form-input" style="width: auto; padding: 0.25rem 0.5rem; font-size: 0.82rem; margin: 0;"></select>
              </div>

              <select name="h_scope" id="selHoursScope" class="form-input" style="width: auto; padding: 0.25rem 0.5rem; font-size: 0.82rem; margin: 0;">
                <option value="single" selected>Tik šiai konkrečiai dienai</option>
                <option value="weekly">Visoms šios savaitės dienoms (visada)</option>
              </select>

              <button type="button" class="btn btn-secondary" style="font-size: 0.74rem; padding: 0.3rem 0.65rem;" onclick="setFullDay24Hours()" title="Nustatyti 00:00 – 24:00 (visą parą, įskaitant naktį)">
                🌙 00–24 val.
              </button>

              <button type="submit" class="btn btn-primary" style="font-size: 0.76rem; padding: 0.32rem 0.8rem; font-weight: 800;">
                💾 Atnaujinti laiką
              </button>
            </form>
          </div>

          <!-- DIENOS VALDYMAS (VISOS DIENOS UŽDARYMAS / ATIDARYMAS) -->
          <div style="display: flex; gap: 0.6rem; flex-wrap: wrap; margin-bottom: 1.25rem; align-items: center; background: rgba(0,0,0,0.3); padding: 0.65rem 0.9rem; border-radius: 8px; border: 1px solid var(--border);">
            <span style="font-size: 0.8rem; font-weight: 700; color: var(--muted);">Dienos valdymas:</span>
            <form method="POST" style="display: inline-block;">
              <input type="hidden" name="action" value="toggle_day_block">
              <input type="hidden" name="b_date" id="dayBlockDate" value="<?= htmlspecialchars($initialSelectedDate) ?>">
              <input type="hidden" name="b_block" value="1">
              <button type="submit" class="btn btn-danger" style="font-size: 0.75rem; padding: 0.3rem 0.65rem;" onclick="return confirm('Ar tikrai norite UŽDARYTI visą šią dieną? Klientai negalės rezervuoti nė vienos valandos.')">
                🔒 Uždaryti visą dieną
              </button>
            </form>
            <form method="POST" style="display: inline-block;">
              <input type="hidden" name="action" value="toggle_day_block">
              <input type="hidden" name="b_date" id="dayUnblockDate" value="<?= htmlspecialchars($initialSelectedDate) ?>">
              <input type="hidden" name="b_block" value="0">
              <button type="submit" class="btn btn-success" style="font-size: 0.75rem; padding: 0.3rem 0.65rem;" onclick="return confirm('Ar tikrai norite ATIDARYTI visus šios dienos uždarytus laikus?')">
                🔓 Atidaryti visą dieną
              </button>
            </form>
          </div>

          <h4 style="font-size: 0.9rem; color: #fff; margin-bottom: 0.6rem;">🕒 Valandinis užimtumas ir valdymas:</h4>
          <div class="hourly-grid" id="hourlyGrid"></div>

          <h4 style="font-size: 0.9rem; color: #fff; margin: 1.25rem 0 0.6rem 0;">📋 Šios dienos rezervacijos:</h4>
          <div id="dayBookingsList"></div>
        </div>

      </div>

      <!-- MODALINIS LANGAS: RANKINĖ REZERVACIJA (TELEFONU) -->
      <div id="manualModal" class="modal-overlay">
        <div class="modal-box">
          <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1.25rem;">
            <h3 style="font-family: 'Outfit'; font-size: 1.25rem;">+ Užsakymas telefonu</h3>
            <button onclick="closeManualModal()" style="background:none; border:none; color:var(--muted); font-size:1.5rem; cursor:pointer;">✕</button>
          </div>

          <form method="POST">
            <input type="hidden" name="action" value="add_manual_res">
            <input type="hidden" name="m_iso_date" id="m_iso_date" value="<?= htmlspecialchars($initialSelectedDate) ?>">

            <div style="margin-bottom: 0.75rem;">
              <label style="display:block; font-size:0.8rem; color:var(--muted); margin-bottom:0.2rem;">Kliento vardas:</label>
              <input type="text" name="m_name" class="form-input" placeholder="Vardas Pavardė" required style="margin-bottom:0;">
            </div>

            <div style="margin-bottom: 0.75rem;">
              <label style="display:block; font-size:0.8rem; color:var(--muted); margin-bottom:0.2rem;">Telefono numeris:</label>
              <input type="text" name="m_phone" class="form-input" placeholder="+370..." required style="margin-bottom:0;">
            </div>

            <div style="margin-bottom: 0.75rem;">
              <label style="display:block; font-size:0.8rem; color:var(--muted); margin-bottom:0.2rem;">El. paštas (patvirtinimo siuntimui):</label>
              <input type="email" name="m_email" class="form-input" placeholder="klientas@gmail.com" style="margin-bottom:0.25rem;">
              <div style="font-size:0.75rem; color:#34d399; line-height:1.3;">✉️ Nurodžius el. paštą, klientas automatiškai gaus oficialų ThrowHouse patvirtinimo laišką.</div>
            </div>

            <div style="display:grid; grid-template-columns: 1fr 1fr; gap:0.75rem; margin-bottom: 0.75rem;">
              <div>
                <label style="display:block; font-size:0.8rem; color:var(--muted); margin-bottom:0.2rem;">Pramoga:</label>
                <select name="m_activity" id="m_activity" class="form-input" style="margin-bottom:0;" onchange="updateManualLaneSelect()">
                  <option value="Pykčio kambarys">Pykčio kambarys (<?= $adminPromoActive ? '25 € - Akcija' : '30 €' ?>)</option>
                  <option value="Kirvių mėtymas">Kirvių mėtymas (<?= $adminPromoActive ? '25 € - Akcija' : '30 €' ?>)</option>
                  <option value="KOMBO paketas">KOMBO paketas (<?= $adminPromoActive ? '45 € - Akcija' : '50 €' ?>)</option>
                </select>
              </div>
              <div id="m_lane_wrapper" style="display:none;">
                <label style="display:block; font-size:0.8rem; color:var(--muted); margin-bottom:0.2rem;">Takelis:</label>
                <select name="m_lane" class="form-input" style="margin-bottom:0;">
                  <option value="Takelis 1">Takelis 1</option>
                  <option value="Takelis 2">Takelis 2</option>
                </select>
              </div>
            </div>

            <div style="display:grid; grid-template-columns: 1fr 1fr; gap:0.75rem; margin-bottom: 1.25rem;">
              <div>
                <label style="display:block; font-size:0.8rem; color:var(--muted); margin-bottom:0.2rem;">Valanda:</label>
                <select name="m_time" id="m_time" class="form-input" style="margin-bottom:0;"></select>
              </div>
              <div>
                <label style="display:block; font-size:0.8rem; color:var(--muted); margin-bottom:0.2rem;">Kaina:</label>
                <input type="text" name="m_price" id="m_price" class="form-input" value="<?= $adminPromoActive ? '25 €' : '30 €' ?>" style="margin-bottom:0;">
              </div>
            </div>

            <button type="submit" class="btn btn-primary" style="width: 100%; justify-content: center;">
              Išsaugoti rezervaciją ➔
            </button>
          </form>
        </div>
      </div>
    <?php endif; ?>

    <!-- ======================================================= -->
    <!-- 2 TAB: PILNAS REZERVACIJŲ SĄRAŠAS                        -->
    <!-- ======================================================= -->
    <?php if ($currentTab === 'rezervacijos'): ?>
      <div class="table-card">
        <div class="table-head">
          <h3>Klientų rezervacijos</h3>
          <span style="font-size: 0.85rem; color: var(--muted);">Iš viso: <?= count($clientReservations) ?></span>
        </div>
        <div style="overflow-x: auto;">
          <table>
            <thead>
              <tr>
                <th>ID</th>
                <th>Data ir Laikas</th>
                <th>Klientas</th>
                <th>Telefonas / El. paštas</th>
                <th>Pramoga</th>
                <th>Dalyviai</th>
                <th>Suma</th>
                <th>Būsena</th>
                <th>Veiksmas</th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($clientReservations)): ?>
                <tr>
                  <td colspan="9" style="text-align: center; padding: 3rem; color: var(--muted);">Rezervacijų sąrašas tuščias.</td>
                </tr>
              <?php else: ?>
                <?php foreach (array_reverse($clientReservations) as $r): ?>
                  <tr>
                    <td><code><?= htmlspecialchars($r['id'] ?? '') ?></code></td>
                    <td><strong><?= htmlspecialchars($r['date'] ?? '') ?></strong><br><span style="color: var(--accent);"><?= htmlspecialchars($r['time'] ?? '') ?> val.</span></td>
                    <td><strong><?= htmlspecialchars($r['name'] ?? '') ?></strong></td>
                    <td>
                      <a href="tel:<?= htmlspecialchars($r['phone'] ?? '') ?>" style="color:#fff; font-weight:bold; text-decoration:none;">📞 <?= htmlspecialchars($r['phone'] ?? '') ?></a><br>
                      <?php if (!empty($r['email'])): ?>
                        <a href="mailto:<?= htmlspecialchars($r['email'] ?? '') ?>" style="color: var(--muted); font-size: 0.8rem; text-decoration:none;">✉️ <?= htmlspecialchars($r['email'] ?? '') ?></a>
                        <?php if (!empty($r['confirmation_sent'])): ?>
                          <div style="font-size: 0.72rem; color: #34d399; margin-top: 2px;">✉️ Patvirtinta: <?= htmlspecialchars($r['confirmation_sent']) ?></div>
                        <?php endif; ?>
                        <?php if (!empty($r['review_email_sent'])): ?>
                          <div style="font-size: 0.72rem; color: #fbbf24; margin-top: 1px;">⭐ Atsiliepimas: <?= htmlspecialchars($r['review_email_sent']) ?></div>
                        <?php endif; ?>
                      <?php else: ?>
                        <span style="color: #64748b; font-size: 0.75rem; font-style: italic;">El. paštas nenurodytas</span>
                      <?php endif; ?>
                    </td>
                    <td><?= htmlspecialchars($r['activity'] ?? '') ?> <?= !empty($r['lane']) ? '<br><small style="color:var(--accent);">('.htmlspecialchars($r['lane']).')</small>' : '' ?></td>
                    <td><?= htmlspecialchars($r['count'] ?? 1) ?> asm.</td>
                    <td><strong style="color: var(--accent);"><?= htmlspecialchars($r['price'] ?? '') ?></strong></td>
                    <td>
                      <span class="badge <?= ($r['status'] ?? '') === 'Įvykusi' ? 'badge-success' : (($r['status'] ?? '') === 'Atšaukta' ? 'badge-canceled' : 'badge-pending') ?>">
                        <?= htmlspecialchars($r['status'] ?? 'Gauta') ?>
                      </span>
                    </td>
                    <td style="white-space: nowrap;">
                      <button type="button" class="btn btn-secondary" style="font-size:0.75rem; padding:0.25rem 0.5rem; margin-right:3px;" onclick='openEditModal(<?= htmlspecialchars(json_encode($r, JSON_UNESCAPED_UNICODE), ENT_QUOTES, "UTF-8") ?>)' title="Redaguoti rezervaciją">✏️</button>
                      <form method="POST" style="display: inline-block;">
                        <input type="hidden" name="action" value="update_res_status">
                        <input type="hidden" name="redirect_tab" value="rezervacijos">
                        <input type="hidden" name="res_id" value="<?= htmlspecialchars($r['id'] ?? '') ?>">
                        <select name="new_status" onchange="this.form.submit()" style="background:#090a0f; color:#fff; border:1px solid var(--border); padding:0.3rem 0.45rem; border-radius:6px; font-size:0.8rem; cursor:pointer;">
                          <option value="Gauta" <?= ($r['status'] ?? '') === 'Gauta' ? 'selected' : '' ?>>Gauta</option>
                          <option value="Patvirtinta" <?= ($r['status'] ?? '') === 'Patvirtinta' ? 'selected' : '' ?>>Patvirtinta</option>
                          <option value="Įvykusi" <?= ($r['status'] ?? '') === 'Įvykusi' ? 'selected' : '' ?>>Įvykusi</option>
                          <option value="Atšaukta" <?= ($r['status'] ?? '') === 'Atšaukta' ? 'selected' : '' ?>>Atšaukta</option>
                          <option value="Uždaryta" <?= ($r['status'] ?? '') === 'Uždaryta' ? 'selected' : '' ?>>Uždaryta</option>
                        </select>
                      </form>

                      <!-- SIŪSTI PATVIRTINIMĄ -->
                      <?php if (!empty($r['email'])): ?>
                        <form method="POST" style="display: inline-block; margin-left: 3px;" onsubmit="return confirm('Ar išsiųsti rezervacijos patvirtinimo el. laišką klientui (<?= htmlspecialchars($r['email'] ?? '') ?>)?')">
                          <input type="hidden" name="action" value="send_confirmation_email">
                          <input type="hidden" name="redirect_tab" value="rezervacijos">
                          <input type="hidden" name="res_id" value="<?= htmlspecialchars($r['id'] ?? '') ?>">
                          <button type="submit" class="btn btn-secondary" style="font-size:0.75rem; padding:0.25rem 0.5rem; background:rgba(16,185,129,0.12); border-color:rgba(16,185,129,0.35); color:#34d399;" title="<?= !empty($r['confirmation_sent']) ? 'Patvirtinimas jau išsiųstas (' . htmlspecialchars($r['confirmation_sent']) . '). Paspauskite, jei norite išsiųsti pakartotinai.' : 'Išsiųsti patvirtinimo el. laišką klientui' ?>">
                            ✉️<?= !empty($r['confirmation_sent']) ? '✓' : '' ?>
                          </button>
                        </form>
                      <?php else: ?>
                        <button type="button" class="btn btn-secondary" style="font-size:0.75rem; padding:0.25rem 0.5rem; margin-left:3px; opacity:0.35; cursor:not-allowed;" title="El. paštas nenurodytas. Paspauskite ✏️ Redaguoti ir įrašykite el. paštą." disabled>✉️</button>
                      <?php endif; ?>

                      <!-- SIŪSTI ATSILIEPIMO KVIETIMĄ -->
                      <?php if (!empty($r['email'])): ?>
                        <form method="POST" style="display: inline-block; margin-left: 3px;" onsubmit="return confirm('Ar išsiųsti padėkos ir Google atsiliepimo kvietimo el. laišką klientui (<?= htmlspecialchars($r['email'] ?? '') ?>)?')">
                          <input type="hidden" name="action" value="send_review_request_email">
                          <input type="hidden" name="redirect_tab" value="rezervacijos">
                          <input type="hidden" name="res_id" value="<?= htmlspecialchars($r['id'] ?? '') ?>">
                          <button type="submit" class="btn btn-secondary" style="font-size:0.75rem; padding:0.25rem 0.5rem; background:rgba(184,20,27,0.15); border-color:rgba(184,20,27,0.4); color:#fbbf24;" title="<?= !empty($r['review_email_sent']) ? 'Atsiliepimo kvietimas jau išsiųstas (' . htmlspecialchars($r['review_email_sent']) . '). Paspauskite, jei norite pakartoti.' : 'Išsiųsti padėkos ir Google atsiliepimo kvietimo el. laišką' ?>">
                            ⭐<?= !empty($r['review_email_sent']) ? '✓' : '' ?>
                          </button>
                        </form>
                      <?php else: ?>
                        <button type="button" class="btn btn-secondary" style="font-size:0.75rem; padding:0.25rem 0.5rem; margin-left:3px; opacity:0.35; cursor:not-allowed;" title="El. paštas nenurodytas. Paspauskite ✏️ Redaguoti ir įrašykite el. paštą." disabled>⭐</button>
                      <?php endif; ?>

                      <form method="POST" style="display: inline-block; margin-left: 4px;" onsubmit="return confirm('Ar tikrai norite pašalinti šią rezervaciją?')">
                        <input type="hidden" name="action" value="delete_res">
                        <input type="hidden" name="redirect_tab" value="rezervacijos">
                        <input type="hidden" name="del_id" value="<?= htmlspecialchars($r['id'] ?? '') ?>">
                        <button type="submit" style="background:none; border:none; color:#ef4444; cursor:pointer; font-size:0.9rem;" title="Ištrinti">🗑️</button>
                      </form>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    <?php endif; ?>

    <!-- ======================================================= -->
    <!-- 3 TAB: DOVANŲ KUPONAI                                   -->
    <!-- ======================================================= -->
    <?php if ($currentTab === 'kuponai'): ?>
      <div style="display: grid; grid-template-columns: 2fr 1fr; gap: 2rem; align-items: flex-start;">
        <div class="table-card">
          <div class="table-head" style="flex-wrap: wrap; gap: 0.75rem; align-items: center;">
            <div>
              <h3>Dovanų kuponų apskaita</h3>
              <span style="font-size: 0.85rem; color: var(--muted);">Aktyvių: <?= $activeCoupons ?> | Iš viso: <?= count($coupons) ?></span>
            </div>
            <div style="min-width: 260px; flex: 1; max-width: 420px; position: relative;">
              <input type="text" id="couponSearchInput" placeholder="🔍 Ieškoti kupono (vardas, gavėjas, kodas, suma)..." class="form-input" style="margin-bottom: 0; padding-left: 2.2rem; font-size: 0.85rem; padding-top: 0.5rem; padding-bottom: 0.5rem;" oninput="filterCouponsTable()">
              <span style="position: absolute; left: 0.75rem; top: 50%; transform: translateY(-50%); pointer-events: none; opacity: 0.5;">🔍</span>
            </div>
          </div>
          <div id="couponSearchSummary" style="display: none; padding: 0.5rem 1.5rem; font-size: 0.8rem; background: rgba(184, 20, 27, 0.08); border-bottom: 1px solid rgba(184, 20, 27, 0.2); color: var(--accent);"></div>
          <div style="overflow-x: auto;">
            <table>
              <thead>
                <tr>
                  <th>Kupono kodas</th>
                  <th>Vertė</th>
                  <th>Pirkėjas / Gavėjas</th>
                  <th>Galioja iki</th>
                  <th>Būsena</th>
                  <th>Veiksmas</th>
                </tr>
              </thead>
              <tbody id="couponsTableBody">
                <tr id="noCouponsFoundRow" style="display: none;">
                  <td colspan="6" style="text-align: center; padding: 2.5rem; color: var(--muted);">Pagal nurodytą paiešką dovanų kuponų nerasta.</td>
                </tr>
                <?php if (empty($coupons)): ?>
                  <tr>
                    <td colspan="6" style="text-align: center; padding: 3rem; color: var(--muted);">Dovanų kuponų kol kas neparduota.</td>
                  </tr>
                <?php else: ?>
                  <?php foreach (array_reverse($coupons) as $c): 
                    $searchData = strtolower(
                      ($c['code'] ?? '') . ' ' . 
                      ($c['buyer'] ?? '') . ' ' . 
                      ($c['recipient'] ?? '') . ' ' . 
                      ($c['amount'] ?? '') . ' ' . 
                      ($c['target_type'] ?? '') . ' ' . 
                      ($c['greeting'] ?? '') . ' ' . 
                      ($c['delivery_method'] ?? '') . ' ' . 
                      ($c['delivery_address'] ?? '') . ' ' . 
                      ($c['delivery_name'] ?? '') . ' ' . 
                      ($c['delivery_phone'] ?? '') . ' ' . 
                      ($c['delivery_status'] ?? '') . ' ' . 
                      ($c['status'] ?? '')
                    );
                    $isPhysical = !empty($c['is_physical']);
                    $delStatus = $c['delivery_status'] ?? 'Laukiama išsiuntimo';
                    $isShipped = ($delStatus === 'Išsiųsta');
                  ?>
                    <tr class="coupon-item-row" data-search="<?= htmlspecialchars($searchData) ?>">
                      <td>
                        <strong style="font-family:'Outfit'; font-size:1.05rem; letter-spacing:0.05em; color:var(--accent);">
                          <?= htmlspecialchars($c['code'] ?? '') ?>
                        </strong>
                        <?php if ($isPhysical): ?>
                          <br><span style="display:inline-block; margin-top:4px; background:rgba(234,88,12,0.15); color:#ea580c; border:1px solid rgba(234,88,12,0.35); font-size:0.7rem; font-weight:700; padding:2px 6px; border-radius:4px;">📦 Fizinis (+5 € ir +3 € siunt.)</span>
                        <?php endif; ?>
                      </td>
                      <td>
                        <strong style="font-size: 1.1rem;"><?= htmlspecialchars($c['amount'] ?? '') ?> €</strong>
                        <?php if (!empty($c['paid_price'])): ?>
                          <br><span style="font-size: 0.75rem; color: #94a3b8;" title="Galutinė sumokėta kaina">Mokėta: <?= htmlspecialchars($c['paid_price']) ?> €</span>
                        <?php endif; ?>
                      </td>
                      <td>
                        <strong><?= htmlspecialchars($c['buyer'] ?? 'Nenurodyta') ?></strong>
                        <?php if (!empty($c['recipient'])): ?>
                          <br><span style="font-size: 0.8rem; color: #cbd5e1;">Gavėjas: <?= htmlspecialchars($c['recipient']) ?></span>
                        <?php endif; ?>
                        <?php if (!empty($c['target_type'])): ?>
                          <br><span style="font-size: 0.75rem; color: var(--accent); font-weight: 600;"><?= htmlspecialchars($c['target_type']) ?></span>
                        <?php endif; ?>
                        <?php if (!empty($c['greeting'])): ?>
                          <br><span style="font-size: 0.75rem; color: #94a3b8; font-style: italic;">„<?= htmlspecialchars($c['greeting']) ?>“</span>
                        <?php endif; ?>

                        <?php if ($isPhysical): ?>
                          <div style="margin-top: 6px; padding: 6px 9px; background: rgba(234, 88, 12, 0.08); border: 1px solid rgba(234, 88, 12, 0.25); border-radius: 6px; font-size: 0.78rem; line-height: 1.45;">
                            <strong style="color: #ea580c;">📦 SIUNTIMO DUOMENYS:</strong><br>
                            • <strong>Būdas:</strong> <?= htmlspecialchars($c['delivery_method'] ?? 'LP Express paštomatas') ?><br>
                            • <strong>Paštomatas:</strong> <span style="color: #fff;"><?= htmlspecialchars($c['delivery_address'] ?? 'Nenurodyta') ?></span><br>
                            • <strong>Gavėjas:</strong> <?= htmlspecialchars($c['delivery_name'] ?? $c['buyer'] ?? '') ?> (tel. <a href="tel:<?= htmlspecialchars($c['delivery_phone'] ?? '') ?>" style="color:#60a5fa;"><?= htmlspecialchars($c['delivery_phone'] ?? '') ?></a>)
                            <?php if (!empty($c['delivery_notes'])): ?>
                              <br>• <strong>Pastaba:</strong> <em><?= htmlspecialchars($c['delivery_notes']) ?></em>
                            <?php endif; ?>
                          </div>
                        <?php endif; ?>
                      </td>
                      <td><?= htmlspecialchars($c['expires_at'] ?? '') ?></td>
                      <td>
                        <span class="badge <?= ($c['status'] ?? '') === 'Aktyvus' || strpos($c['status'] ?? '', 'Aktyvus') !== false ? 'badge-success' : 'badge-canceled' ?>">
                          <?= htmlspecialchars($c['status'] ?? 'Aktyvus') ?>
                        </span>

                        <?php if ($isPhysical): ?>
                          <div style="margin-top: 6px;">
                            <span class="badge <?= $isShipped ? 'badge-success' : 'badge-pending' ?>" style="font-size: 0.72rem; padding: 2px 7px;">
                              <?= $isShipped ? '🚚 Išsiųsta' : '⏳ Laukiama išsiuntimo' ?>
                            </span>
                            <?php if (!empty($c['shipped_at'])): ?>
                              <span style="font-size: 0.7rem; color: #94a3b8; display: block; margin-top: 2px;">Išsiųsta: <?= htmlspecialchars($c['shipped_at']) ?></span>
                            <?php endif; ?>
                          </div>
                        <?php endif; ?>
                      </td>
                      <td>
                        <div style="display: flex; gap: 0.4rem; align-items: center; flex-wrap: wrap;">
                          <a href="kuponas_print.php?code=<?= urlencode($c['code'] ?? '') ?>" target="_blank" class="btn btn-secondary" style="font-size: 0.75rem; padding: 0.35rem 0.6rem; text-decoration: none; display: inline-flex; align-items: center; gap: 4px;" title="Atidaryti kuponą peržiūrai ir spausdinimui">
                            🖨️ PDF
                          </a>
                          
                          <?php if ($isPhysical): ?>
                            <form method="POST" style="margin: 0;">
                              <input type="hidden" name="action" value="toggle_delivery_status">
                              <input type="hidden" name="coupon_code" value="<?= htmlspecialchars($c['code'] ?? '') ?>">
                              <button type="submit" class="btn <?= $isShipped ? 'btn-secondary' : 'btn-primary' ?>" style="font-size: 0.72rem; padding: 0.35rem 0.55rem; <?= !$isShipped ? 'background:#ea580c; border-color:#c2410c;' : '' ?>" title="Pakeisti fizinio kupono išsiuntimo būseną">
                                <?= $isShipped ? '↩️ Grąžinti' : '📦 Išsiųsta' ?>
                              </button>
                            </form>
                          <?php endif; ?>

                          <form method="POST" style="margin: 0;">
                            <input type="hidden" name="action" value="toggle_coupon">
                            <input type="hidden" name="coupon_code" value="<?= htmlspecialchars($c['code'] ?? '') ?>">
                            <button type="submit" class="btn <?= ($c['status'] ?? '') === 'Aktyvus' ? 'btn-danger' : 'btn-success' ?>" style="font-size: 0.75rem; padding: 0.35rem 0.65rem;">
                              <?= ($c['status'] ?? '') === 'Aktyvus' ? 'Panaudotas' : 'Aktyvus' ?>
                            </button>
                          </form>
                          <form method="POST" style="margin: 0;" onsubmit="return confirm('Ar tikrai norite IŠTRINTI dovanų kuponą <?= htmlspecialchars($c['code'] ?? '') ?>? Šis veiksmas negrįžtamas.');">
                            <input type="hidden" name="action" value="delete_coupon">
                            <input type="hidden" name="coupon_code" value="<?= htmlspecialchars($c['code'] ?? '') ?>">
                            <button type="submit" class="btn btn-secondary" style="font-size: 0.75rem; padding: 0.35rem 0.6rem; color: #ef4444; border-color: rgba(239, 68, 68, 0.4); display: inline-flex; align-items: center; gap: 3px;" title="Ištrinti kuponą">
                              🗑️ Trinti
                            </button>
                          </form>
                        </div>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
        </div>

        <script>
        function filterCouponsTable() {
          const input = document.getElementById('couponSearchInput');
          if (!input) return;
          const q = input.value.toLowerCase().trim();
          const rows = document.querySelectorAll('.coupon-item-row');
          const summary = document.getElementById('couponSearchSummary');
          const noMatch = document.getElementById('noCouponsFoundRow');
          let matched = 0;

          rows.forEach(function(row) {
            const text = row.getAttribute('data-search') || row.textContent.toLowerCase();
            if (!q || text.indexOf(q) !== -1) {
              row.style.display = '';
              matched++;
            } else {
              row.style.display = 'none';
            }
          });

          if (noMatch) {
            noMatch.style.display = (matched === 0 && rows.length > 0 && q) ? '' : 'none';
          }

          if (summary) {
            if (q) {
              summary.style.display = 'block';
              summary.innerHTML = 'Rasta kuponų: <strong>' + matched + '</strong> iš ' + rows.length;
            } else {
              summary.style.display = 'none';
            }
          }
        }
        </script>

        <!-- RANKINIS KUPONO SUKŪRIMAS -->
        <div style="background: var(--surface); border: 1px solid var(--border); border-radius: 14px; padding: 1.75rem;">
          <h3 style="font-family: 'Outfit'; font-size: 1.25rem; margin-bottom: 0.5rem;">Sukurti kuponą vietoje</h3>
          <p style="color: var(--muted); font-size: 0.85rem; margin-bottom: 1.25rem;">
            Jei klientas perka dovanų kuponą tiesiogiai pas jus salėje, galite greitai sugeneruoti kodą rankiniu būdu.
          </p>

          <form method="POST">
            <input type="hidden" name="action" value="create_coupon">
            
            <div style="margin-bottom: 1rem;">
              <label style="display: block; font-size: 0.8rem; font-weight: 700; color: var(--muted); margin-bottom: 0.3rem;">Kupono vertė:</label>
              <select name="amount" class="form-input" style="margin-bottom: 0;">
                <option value="30">30 € (Pramogos kuponas)</option>
                <option value="50">50 € (KOMBO kuponas)</option>
                <option value="100">100 € (VIP šventė)</option>
              </select>
            </div>

            <div style="margin-bottom: 1rem;">
              <label style="display: block; font-size: 0.8rem; font-weight: 700; color: var(--muted); margin-bottom: 0.3rem;">Pirkėjo vardas / tel.:</label>
              <input type="text" name="buyer" class="form-input" placeholder="Vardas Pavardė" style="margin-bottom: 0;" required>
            </div>

            <div style="margin-bottom: 1.5rem;">
              <label style="display: block; font-size: 0.8rem; font-weight: 700; color: var(--muted); margin-bottom: 0.3rem;">Kam dovanojama (neprivaloma):</label>
              <input type="text" name="recipient" class="form-input" placeholder="Gavėjo vardas" style="margin-bottom: 0;">
            </div>

            <button type="submit" class="btn btn-primary" style="width: 100%; justify-content: center;">
              + Sugeneruoti kuponą
            </button>
          </form>
        </div>

        <!-- BANDOMASIS KUPONO SIUNTIMAS Į EL. PAŠTĄ -->
        <div style="background: var(--surface); border: 1px solid var(--border); border-radius: 14px; padding: 1.75rem; margin-top: 1.5rem;">
          <h3 style="font-family: 'Outfit'; font-size: 1.25rem; margin-bottom: 0.5rem; display: flex; align-items: center; gap: 0.5rem;">
            🧪 Bandomasis kuponas
          </h3>
          <p style="color: var(--muted); font-size: 0.85rem; margin-bottom: 1.25rem;">
            Atsiųskite sau bandomąjį el. laišką su oficialiu PDF kuponu, kad pamatytumėte, kaip viską mato klientas:
          </p>

          <form method="POST">
            <input type="hidden" name="action" value="send_test_coupon">

            <div style="margin-bottom: 1rem;">
              <label style="display: block; font-size: 0.8rem; font-weight: 700; color: var(--muted); margin-bottom: 0.3rem;">Gavėjo el. pašto adresas:</label>
              <input type="email" name="test_coupon_email" class="form-input" value="<?= htmlspecialchars($emailCfg['admin_email'] ?? 'info@throwhouse.lt') ?>" placeholder="vardas@gmail.com" style="margin-bottom: 0;" required>
            </div>

            <div style="margin-bottom: 1.5rem;">
              <label style="display: block; font-size: 0.8rem; font-weight: 700; color: var(--muted); margin-bottom: 0.3rem;">Kupono vertė:</label>
              <select name="amount" class="form-input" style="margin-bottom: 0;">
                <option value="30">30 €</option>
                <option value="50" selected>50 €</option>
                <option value="100">100 €</option>
              </select>
            </div>

            <button type="submit" class="btn btn-secondary" style="width: 100%; justify-content: center; font-weight: 700; color: #fff; border-color: var(--accent);">
              🚀 Siųsti bandomąjį kuponą su PDF
            </button>
          </form>
        </div>
      </div>
    <?php endif; ?>

    <!-- ======================================================= -->
    <!-- 4 TAB: SVETAINĖS NUSTATYMAI (TVS / CMS)                 -->
    <!-- ======================================================= -->
    <?php if ($currentTab === 'nustatymai'): 
      $cfg = loadSettingsData($settingsFile, $settingsDbFile);
      $promo = $cfg['promo'] ?? [
          'enabled' => true,
          'discount' => 5,
          'title' => '🔥 ŽAIBIŠKA AKCIJA: -5 € VISOMS REZERVACIJOMS IR KUPONAMS!',
          'subtitle' => 'Šiuo metu atliekamoms rezervacijoms ir dovanų kuponams nuolaida pritaikoma automatiškai.',
          'end_time' => date('Y-m-d\TH:i', strtotime('+48 hours')),
          'apply_to_coupons' => true
      ];
      $promoEndTs = !empty($promo['end_time']) ? strtotime($promo['end_time']) : 0;
      $isPromoActive = !empty($promo['enabled']) && ($promoEndTs > time());
      $b = $cfg['banner'] ?? [];
      $p = $cfg['prices'] ?? [];
      $h = $cfg['hours'] ?? [];
      $c = $cfg['contacts'] ?? [];
      $faq = $cfg['faq'] ?? [];
    ?>
      <div style="max-width: 980px; margin: 0 auto;">
        
        <div style="background: rgba(184, 20, 27, 0.08); border: 1px solid rgba(184, 20, 27, 0.35); border-radius: 12px; padding: 1.25rem 1.5rem; margin-bottom: 2rem; display: flex; align-items: flex-start; gap: 1rem;">
          <div style="font-size: 2rem; line-height: 1;">⚙️</div>
          <div>
            <h2 style="font-size: 1.25rem; font-weight: 800; color: #fff; margin-bottom: 0.25rem;">Svetainės Turinio Valdymas (TVS)</h2>
            <p style="color: var(--muted); font-size: 0.88rem; line-height: 1.5;">
              Čia galite bet kada pakeisti bet kurį svetainės elementą: kainas, akcijas, darbo laiką, kontaktus ar įjungti ryškų pranešimų banerį viršuje.
              Paspaudus <strong>„Išsaugoti nustatymus“</strong>, visa internetinė svetainė atsinaujins akimirksniu gyvai!
            </p>
          </div>
        </div>

        <form method="POST">
          <input type="hidden" name="action" value="save_site_settings">

          <!-- 0. ŽAIBIŠKA AKCIJA (PROMO / NUOLAIDOS VALDYMAS) -->
          <div class="table-wrap" style="padding: 1.5rem; margin-bottom: 1.5rem; border: 2px solid <?= $isPromoActive ? '#22c55e' : 'var(--accent)' ?>; box-shadow: 0 0 25px <?= $isPromoActive ? 'rgba(34, 197, 94, 0.2)' : 'rgba(184, 20, 27, 0.15)' ?>;">
            <div style="display: flex; align-items: center; justify-content: space-between; border-bottom: 1px solid var(--border); padding-bottom: 0.75rem; margin-bottom: 1.25rem; flex-wrap: wrap; gap: 0.75rem;">
              <div>
                <h3 style="font-size: 1.15rem; font-weight: 800; color: #fff; display: flex; align-items: center; gap: 0.5rem; margin-bottom: 0.25rem;">
                  🔥 Žaibiška akcija (Nuolaida rezervacijoms ir kuponams)
                </h3>
                <span style="font-size: 0.82rem; font-weight: 700; color: <?= $isPromoActive ? '#22c55e' : '#94a3b8' ?>;">
                  <?= $isPromoActive ? '🟢 ŠIUO METU AKTYVI (Svetainėje automatiškai taikoma -' . htmlspecialchars($promo['discount'] ?? 5) . ' € nuolaida)' : '⚪ Šiuo metu neaktyvi (arba pasibaigusi)' ?>
                </span>
              </div>
              <label style="display: flex; align-items: center; gap: 0.5rem; cursor: pointer; background: <?= $isPromoActive ? 'rgba(34, 197, 94, 0.15)' : 'rgba(255,255,255,0.05)' ?>; padding: 0.5rem 1rem; border-radius: 8px; border: 1px solid <?= $isPromoActive ? '#22c55e' : 'var(--border)' ?>;">
                <input type="checkbox" name="promo_enabled" id="promo_enabled" value="1" <?= !empty($promo['enabled']) ? 'checked' : '' ?> style="width: 18px; height: 18px; accent-color: #22c55e; cursor: pointer;">
                <span style="font-size: 0.9rem; font-weight: 800; color: #fff;">Įjungti akciją svetainėje</span>
              </label>
            </div>

            <div style="display: grid; grid-template-columns: 140px 1fr 1fr; gap: 1rem; margin-bottom: 1rem;">
              <div>
                <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--muted); margin-bottom: 0.3rem;">Nuolaidos suma (€):</label>
                <input type="number" step="1" min="1" name="promo_discount" class="form-input" value="<?= htmlspecialchars($promo['discount'] ?? 5) ?>" required style="margin-bottom: 0; font-weight: 800; color: #22c55e; font-size: 1.1rem;">
              </div>
              <div>
                <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--muted); margin-bottom: 0.3rem;">Akcijos pabaiga (Data ir Laikas):</label>
                <input type="datetime-local" name="promo_end_time" id="promo_end_time" class="form-input" value="<?= htmlspecialchars(!empty($promo['end_time']) ? date('Y-m-d\TH:i', strtotime($promo['end_time'])) : date('Y-m-d\TH:i', strtotime('+48 hours'))) ?>" required style="margin-bottom: 0; font-weight: 700;">
              </div>
              <div>
                <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--muted); margin-bottom: 0.3rem;">Greiti nustatymai (1 paspaudimu):</label>
                <div style="display: flex; gap: 0.4rem; flex-wrap: wrap;">
                  <button type="button" class="btn btn-secondary" style="font-size: 0.75rem; padding: 0.4rem 0.65rem;" onclick="setPromoHours(48)">+48 val.</button>
                  <button type="button" class="btn btn-secondary" style="font-size: 0.75rem; padding: 0.4rem 0.65rem;" onclick="setPromoHours(24)">+24 val.</button>
                  <button type="button" class="btn btn-secondary" style="font-size: 0.75rem; padding: 0.4rem 0.65rem;" onclick="setPromoWeekend()">Iki sekmadienio</button>
                </div>
              </div>
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 1rem; margin-bottom: 1rem;">
              <div>
                <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--muted); margin-bottom: 0.3rem;">Akcijos antraštė (lentelėje ir viršuje):</label>
                <input type="text" name="promo_title" class="form-input" value="<?= htmlspecialchars($promo['title'] ?? '🔥 ŽAIBIŠKA AKCIJA: -5 € VISOMS REZERVACIJOMS IR KUPONAMS!') ?>" style="margin-bottom: 0;">
              </div>
              <div>
                <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--muted); margin-bottom: 0.3rem;">Akcijos paaiškinimas (lentelėje):</label>
                <input type="text" name="promo_subtitle" class="form-input" value="<?= htmlspecialchars($promo['subtitle'] ?? 'Šiuo metu atliekamoms rezervacijoms ir dovanų kuponams nuolaida pritaikoma automatiškai.') ?>" style="margin-bottom: 0;">
              </div>
            </div>

            <div style="background: rgba(255,255,255,0.03); padding: 0.75rem 1rem; border-radius: 8px; border: 1px solid var(--border); display: flex; align-items: center; justify-content: space-between;">
              <span style="font-size: 0.85rem; color: #cbd5e1;">Taikyti šią nuolaidą ir <strong>dovanų kuponų</strong> pirkimui:</span>
              <label style="display: flex; align-items: center; gap: 0.5rem; cursor: pointer;">
                <input type="checkbox" name="promo_apply_to_coupons" value="1" <?= !empty($promo['apply_to_coupons']) ? 'checked' : '' ?> style="width: 17px; height: 17px; accent-color: var(--accent); cursor: pointer;">
                <span style="font-size: 0.85rem; font-weight: 700; color: #fff;">Taip, taikyti kuponams</span>
              </label>
            </div>
          </div>

          <!-- 1. PRANEŠIMŲ JUOSTA (TOP BANNER) -->
          <div class="table-wrap" style="padding: 1.5rem; margin-bottom: 1.5rem;">
            <div style="display: flex; align-items: center; justify-content: space-between; border-bottom: 1px solid var(--border); padding-bottom: 0.75rem; margin-bottom: 1.25rem;">
              <h3 style="font-size: 1.1rem; font-weight: 800; color: #fff; display: flex; align-items: center; gap: 0.5rem;">
                📢 1. Pranešimų juosta (Baneris svetainės viršuje)
              </h3>
              <label style="display: flex; align-items: center; gap: 0.5rem; cursor: pointer; background: rgba(255,255,255,0.05); padding: 0.4rem 0.8rem; border-radius: 8px; border: 1px solid var(--border);">
                <input type="checkbox" name="banner_enabled" value="1" <?= !empty($b['enabled']) ? 'checked' : '' ?> style="width: 18px; height: 18px; accent-color: var(--accent); cursor: pointer;">
                <span style="font-size: 0.85rem; font-weight: 700; color: #fff;">Įjungti banerį svetainėje</span>
              </label>
            </div>

            <div style="margin-bottom: 1rem;">
              <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--muted); margin-bottom: 0.3rem;">Pranešimo tekstas:</label>
              <input type="text" name="banner_text" class="form-input" value="<?= htmlspecialchars($b['text'] ?? '') ?>" placeholder="pvz. 🔥 Dėmesio: Šį savaitgalį dirbame ilgiau! Rezervuokite laiką iš anksto." style="margin-bottom: 0;">
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1fr 120px; gap: 1rem;">
              <div>
                <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--muted); margin-bottom: 0.3rem;">Mygtuko tekstas (nebūtina):</label>
                <input type="text" name="banner_btn_text" class="form-input" value="<?= htmlspecialchars($b['btn_text'] ?? '') ?>" placeholder="pvz. Rezervuoti laiką ➔" style="margin-bottom: 0;">
              </div>
              <div>
                <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--muted); margin-bottom: 0.3rem;">Mygtuko nuoroda:</label>
                <input type="text" name="banner_btn_link" class="form-input" value="<?= htmlspecialchars($b['btn_link'] ?? '#rezervacija') ?>" placeholder="#rezervacija arba URL" style="margin-bottom: 0;">
              </div>
              <div>
                <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--muted); margin-bottom: 0.3rem;">Fono spalva:</label>
                <input type="color" name="banner_bg_color" value="<?= htmlspecialchars($b['bg_color'] ?? '#b8141b') ?>" style="width: 100%; height: 42px; border: 1px solid var(--border); border-radius: 8px; background: transparent; cursor: pointer;">
              </div>
            </div>
          </div>

          <!-- 2. PRAMOGŲ KAINOS -->
          <div class="table-wrap" style="padding: 1.5rem; margin-bottom: 1.5rem;">
            <div style="border-bottom: 1px solid var(--border); padding-bottom: 0.75rem; margin-bottom: 1.25rem;">
              <h3 style="font-size: 1.1rem; font-weight: 800; color: #fff; display: flex; align-items: center; gap: 0.5rem;">
                💰 2. Pramogų kainos ir sąlygos
              </h3>
              <p style="font-size: 0.8rem; color: var(--muted); margin-top: 0.2rem;">Pakeitus kainas čia, jos automatiškai atsinaujina kainyne, dovanų kuponuose ir rezervacijos skaičiuoklėje.</p>
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1fr 1fr 1fr; gap: 1rem; margin-bottom: 1rem;">
              <div>
                <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--muted); margin-bottom: 0.3rem;">Pykčio kambarys (€):</label>
                <input type="number" step="1" name="p_rage_price" class="form-input" value="<?= htmlspecialchars($p['rage_price'] ?? 30) ?>" required style="margin-bottom: 0; font-weight: 700;">
              </div>
              <div>
                <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--muted); margin-bottom: 0.3rem;">Kirvių mėtymas (€):</label>
                <input type="number" step="1" name="p_axe_price" class="form-input" value="<?= htmlspecialchars($p['axe_price'] ?? 30) ?>" required style="margin-bottom: 0; font-weight: 700;">
              </div>
              <div>
                <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--muted); margin-bottom: 0.3rem;">KOMBO paketas (€):</label>
                <input type="number" step="1" name="p_combo_price" class="form-input" value="<?= htmlspecialchars($p['combo_price'] ?? 50) ?>" required style="margin-bottom: 0; font-weight: 700; color: var(--accent);">
              </div>
              <div>
                <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--muted); margin-bottom: 0.3rem;">Papildomas indas (€/vnt):</label>
                <input type="number" step="0.05" name="p_extra_dish_price" class="form-input" value="<?= htmlspecialchars($p['extra_dish_price'] ?? 0.60) ?>" required style="margin-bottom: 0;">
              </div>
            </div>

            <div>
              <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--muted); margin-bottom: 0.3rem;">Kainyno paantraštė (po antrašte „Pramogų kainos“):</label>
              <input type="text" name="p_pricing_subtitle" class="form-input" value="<?= htmlspecialchars($p['pricing_subtitle'] ?? 'Visi apsaugos reikmenys, instruktažas ir reikalingas inventorius įskaičiuotas į kainą.') ?>" style="margin-bottom: 0;">
            </div>
          </div>

          <!-- 3. DARBO LAIKAS -->
          <div class="table-wrap" style="padding: 1.5rem; margin-bottom: 1.5rem;">
            <div style="border-bottom: 1px solid var(--border); padding-bottom: 0.75rem; margin-bottom: 1.25rem;">
              <h3 style="font-size: 1.1rem; font-weight: 800; color: #fff; display: flex; align-items: center; gap: 0.5rem;">
                🕒 3. Darbo laikas ir rezervacijų valandų nustatymai
              </h3>
              <p style="font-size: 0.8rem; color: var(--muted); margin-top: 0.2rem;">
                Čia nustatytos valandos tiesiogiai atidaro arba uždaro rezervacijos laikus klientams svetainėje.
              </p>
            </div>

            <!-- Savaitės dienų grafiko lentelė -->
            <div style="margin-bottom: 1.5rem;">
              <strong style="display: block; font-size: 0.9rem; color: #fff; margin-bottom: 0.75rem;">
                📅 Savaitės dienų darbo laikas (visoms savaitėms):
              </strong>
              
              <div style="display: flex; flex-direction: column; gap: 0.65rem;">
                <?php
                $schedDays = $cfg['schedule']['days'] ?? [];
                $dayOrder = [
                    '1' => 'Pirmadienis',
                    '2' => 'Antradienis',
                    '3' => 'Trečiadienis',
                    '4' => 'Ketvirtadienis',
                    '5' => 'Penktadienis',
                    '6' => 'Šeštadienis',
                    '0' => 'Sekmadienis'
                ];
                $defaultHours = [
                    '1' => [16, 22], '2' => [16, 22], '3' => [16, 22], '4' => [16, 22],
                    '5' => [9, 24], '6' => [9, 24], '0' => [9, 20]
                ];
                foreach ($dayOrder as $dKey => $dTitle):
                    $curD = $schedDays[$dKey] ?? [];
                    $curEn = isset($curD['enabled']) ? !empty($curD['enabled']) : true;
                    $curStart = intval($curD['start'] ?? $defaultHours[$dKey][0]);
                    $curEnd = intval($curD['end'] ?? $defaultHours[$dKey][1]);
                ?>
                  <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 0.75rem; background: rgba(0,0,0,0.3); border: 1px solid var(--border); border-radius: 8px; padding: 0.65rem 1rem;">
                    <div style="display: flex; align-items: center; gap: 0.75rem; min-width: 170px;">
                      <label style="display: flex; align-items: center; gap: 0.45rem; cursor: pointer; margin: 0;">
                        <input type="checkbox" name="sched_enabled_<?= $dKey ?>" value="1" <?= $curEn ? 'checked' : '' ?> style="accent-color: var(--accent); width: 16px; height: 16px;">
                        <span style="font-weight: 700; color: #fff; font-size: 0.9rem;"><?= $dTitle ?></span>
                      </label>
                    </div>

                    <div style="display: flex; align-items: center; gap: 0.75rem; flex-wrap: wrap;">
                      <div style="display: flex; align-items: center; gap: 4px;">
                        <span style="font-size: 0.8rem; color: var(--muted);">Nuo:</span>
                        <select name="sched_start_<?= $dKey ?>" class="form-input" style="width: auto; padding: 0.35rem 0.65rem; margin: 0; font-size: 0.85rem;">
                          <?php for ($sh = 0; $sh <= 23; $sh++): ?>
                            <option value="<?= $sh ?>" <?= $sh === $curStart ? 'selected' : '' ?>><?= sprintf('%02d:00', $sh) ?></option>
                          <?php endfor; ?>
                        </select>
                      </div>

                      <div style="display: flex; align-items: center; gap: 4px;">
                        <span style="font-size: 0.8rem; color: var(--muted);">Iki:</span>
                        <select name="sched_end_<?= $dKey ?>" class="form-input" style="width: auto; padding: 0.35rem 0.65rem; margin: 0; font-size: 0.85rem;">
                          <?php for ($eh = 1; $eh <= 24; $eh++): ?>
                            <option value="<?= $eh ?>" <?= $eh === $curEnd ? 'selected' : '' ?>><?= sprintf('%02d:00', $eh) ?></option>
                          <?php endfor; ?>
                        </select>
                      </div>
                    </div>
                  </div>
                <?php endforeach; ?>
              </div>
            </div>

            <!-- Konkrečių datų išimtys -->
            <?php $customDates = $cfg['schedule']['custom_dates'] ?? []; ?>
            <?php if (!empty($customDates)): ?>
              <div style="margin-bottom: 1.5rem; background: rgba(59, 130, 246, 0.08); border: 1px dashed #3b82f6; border-radius: 8px; padding: 1rem;">
                <strong style="display: block; font-size: 0.88rem; color: #60a5fa; margin-bottom: 0.5rem;">
                  📌 Konkrečių datų išimtys (Specialios dienos):
                </strong>
                <div style="display: flex; flex-direction: column; gap: 0.5rem;">
                  <?php foreach ($customDates as $cDate => $cVal): ?>
                    <div style="display: flex; justify-content: space-between; align-items: center; background: rgba(0,0,0,0.4); padding: 0.45rem 0.75rem; border-radius: 6px;">
                      <div>
                        <strong style="color: #fff;"><?= htmlspecialchars($cDate) ?></strong>: 
                        <span style="color: var(--accent); font-weight: 700;"><?= sprintf('%02d:00', $cVal['start'] ?? 16) ?> – <?= sprintf('%02d:00', $cVal['end'] ?? 22) ?> val.</span>
                        <?= !empty($cVal['note']) ? '<span style="color: var(--muted); font-size: 0.8rem; margin-left: 6px;">(' . htmlspecialchars($cVal['note']) . ')</span>' : '' ?>
                      </div>
                      <button type="submit" name="del_custom_date" value="<?= htmlspecialchars($cDate) ?>" class="btn btn-danger" style="font-size: 0.72rem; padding: 0.2rem 0.5rem;" onclick="return confirm('Panaikinti šią išimtį?')">
                        ✕ Šalinti išimtį
                      </button>
                    </div>
                  <?php endforeach; ?>
                </div>
              </div>
            <?php endif; ?>

            <div style="border-top: 1px solid var(--border); padding-top: 1.25rem; margin-top: 1.25rem;">
              <strong style="display: block; font-size: 0.88rem; color: #fff; margin-bottom: 0.65rem;">
                📝 Tekstai rodymui svetainėje (aprašymuose, footeryje ir DUK):
              </strong>
              <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 1rem; margin-bottom: 1rem;">
                <div>
                  <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--muted); margin-bottom: 0.3rem;">Darbo dienomis (I–IV):</label>
                  <input type="text" name="h_workdays" class="form-input" value="<?= htmlspecialchars($h['workdays'] ?? 'I–IV: Nedirbame') ?>" required style="margin-bottom: 0;">
                </div>
                <div>
                  <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--muted); margin-bottom: 0.3rem;">Penktadieniais (V):</label>
                  <input type="text" name="h_friday" class="form-input" value="<?= htmlspecialchars($h['friday'] ?? '09:00 - 24:00') ?>" required style="margin-bottom: 0;">
                </div>
                <div>
                  <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--muted); margin-bottom: 0.3rem;">Šeštadieniais (VI):</label>
                  <input type="text" name="h_saturday" class="form-input" value="<?= htmlspecialchars($h['saturday'] ?? '09:00 - 24:00') ?>" required style="margin-bottom: 0;">
                </div>
                <div>
                  <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--muted); margin-bottom: 0.3rem;">Sekmadieniais (VII):</label>
                  <input type="text" name="h_sunday" class="form-input" value="<?= htmlspecialchars($h['sunday'] ?? '09:00 - 20:00') ?>" required style="margin-bottom: 0;">
                </div>
              </div>

              <div>
                <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--muted); margin-bottom: 0.3rem;">Papildoma pastaba (neprivaloma):</label>
                <input type="text" name="h_note" class="form-input" value="<?= htmlspecialchars($h['note'] ?? '') ?>" placeholder="pvz. Rezervacija internetu privaloma iš anksto." style="margin-bottom: 0;">
              </div>
            </div>
          </div>

          <!-- 4. KONTAKTAI IR REKVIZITAI -->
          <div class="table-wrap" style="padding: 1.5rem; margin-bottom: 1.5rem;">
            <div style="border-bottom: 1px solid var(--border); padding-bottom: 0.75rem; margin-bottom: 1.25rem;">
              <h3 style="font-size: 1.1rem; font-weight: 800; color: #fff; display: flex; align-items: center; gap: 0.5rem;">
                📞 4. Kontaktai ir socialiniai tinklai
              </h3>
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 1rem; margin-bottom: 1rem;">
              <div>
                <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--muted); margin-bottom: 0.3rem;">Telefono numeris:</label>
                <input type="text" name="c_phone" class="form-input" value="<?= htmlspecialchars($c['phone'] ?? '+370 619 88009') ?>" required style="margin-bottom: 0;">
              </div>
              <div>
                <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--muted); margin-bottom: 0.3rem;">El. pašto adresas:</label>
                <input type="email" name="c_email" class="form-input" value="<?= htmlspecialchars($c['email'] ?? 'info@throwhouse.lt') ?>" required style="margin-bottom: 0;">
              </div>
            </div>

            <div style="margin-bottom: 1rem;">
              <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--muted); margin-bottom: 0.3rem;">Fizinis adresas:</label>
              <input type="text" name="c_address" class="form-input" value="<?= htmlspecialchars($c['address'] ?? 'Pramonės g. 15, Šiauliai (2-as aukštas)') ?>" required style="margin-bottom: 0;">
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 1rem; margin-bottom: 1rem;">
              <div>
                <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--muted); margin-bottom: 0.3rem;">Google Maps nuoroda:</label>
                <input type="text" name="c_google_maps_url" class="form-input" value="<?= htmlspecialchars($c['google_maps_url'] ?? '') ?>" style="margin-bottom: 0;">
              </div>
              <div>
                <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--muted); margin-bottom: 0.3rem;">Waze navigacijos nuoroda:</label>
                <input type="text" name="c_waze_url" class="form-input" value="<?= htmlspecialchars($c['waze_url'] ?? '') ?>" style="margin-bottom: 0;">
              </div>
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 1rem;">
              <div>
                <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--muted); margin-bottom: 0.3rem;">Instagram nuoroda:</label>
                <input type="text" name="c_instagram_url" class="form-input" value="<?= htmlspecialchars($c['instagram_url'] ?? '') ?>" style="margin-bottom: 0;">
              </div>
              <div>
                <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--muted); margin-bottom: 0.3rem;">Facebook nuoroda:</label>
                <input type="text" name="c_facebook_url" class="form-input" value="<?= htmlspecialchars($c['facebook_url'] ?? '') ?>" style="margin-bottom: 0;">
              </div>
              <div>
                <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--muted); margin-bottom: 0.3rem;">TikTok nuoroda:</label>
                <input type="text" name="c_tiktok_url" class="form-input" value="<?= htmlspecialchars($c['tiktok_url'] ?? '') ?>" style="margin-bottom: 0;">
              </div>
            </div>
          </div>

          <!-- 5. D.U.K. (KLAUSIMAI IR ATSAKYMAI) -->
          <div class="table-wrap" style="padding: 1.5rem; margin-bottom: 2rem;">
            <div style="display: flex; align-items: center; justify-content: space-between; border-bottom: 1px solid var(--border); padding-bottom: 0.75rem; margin-bottom: 1.25rem;">
              <div>
                <h3 style="font-size: 1.1rem; font-weight: 800; color: #fff; display: flex; align-items: center; gap: 0.5rem;">
                  ❓ 5. Dažniausiai užduodami klausimai (D.U.K.)
                </h3>
                <p style="font-size: 0.8rem; color: var(--muted); margin-top: 0.2rem;">Galite redaguoti esamus arba pridėti naujų klausimų.</p>
              </div>
              <button type="button" onclick="addFaqRow()" class="btn btn-secondary" style="font-size: 0.8rem; padding: 0.4rem 0.8rem;">+ Pridėti klausimą</button>
            </div>

            <div id="faqItemsContainer">
              <?php foreach ($faq as $i => $item): ?>
                <div class="faq-admin-card" style="background: rgba(255,255,255,0.02); border: 1px solid var(--border); border-radius: 8px; padding: 1rem; margin-bottom: 1rem; position: relative;">
                  <button type="button" onclick="this.parentElement.remove()" style="position: absolute; top: 0.75rem; right: 0.75rem; background: rgba(239,68,68,0.2); border: 1px solid rgba(239,68,68,0.4); color: #f87171; width: 26px; height: 26px; border-radius: 6px; cursor: pointer; display: flex; align-items: center; justify-content: center; font-weight: 700;">&times;</button>
                  <div style="margin-bottom: 0.6rem; padding-right: 2rem;">
                    <label style="display: block; font-size: 0.75rem; font-weight: 700; color: var(--accent); margin-bottom: 0.2rem;">Klausimas #<?= $i + 1 ?>:</label>
                    <input type="text" name="faq_q[]" class="form-input" value="<?= htmlspecialchars($item['q'] ?? '') ?>" required style="margin-bottom: 0;">
                  </div>
                  <div>
                    <label style="display: block; font-size: 0.75rem; font-weight: 700; color: var(--muted); margin-bottom: 0.2rem;">Atsakymas:</label>
                    <textarea name="faq_a[]" class="form-input" rows="2" required style="margin-bottom: 0; font-family: inherit; font-size: 0.85rem;"><?= htmlspecialchars($item['a'] ?? '') ?></textarea>
                  </div>
                </div>
              <?php endforeach; ?>
            </div>
          </div>

          <!-- IŠSAUGOJIMO MYGTUKAS -->
          <div style="position: sticky; bottom: 1.5rem; z-index: 50; background: rgba(11, 15, 25, 0.95); backdrop-filter: blur(12px); border: 1px solid var(--border); padding: 1.25rem; border-radius: 12px; box-shadow: 0 10px 30px rgba(0,0,0,0.5); display: flex; align-items: center; justify-content: space-between;">
            <div>
              <strong style="color: #fff; font-size: 0.95rem; display: block;">Išsaugoti visus svetainės pakeitimus</strong>
              <span style="color: var(--muted); font-size: 0.8rem;">Pakeitimai įsigalioja lankytojams iškart.</span>
            </div>
            <button type="submit" class="btn btn-primary" style="padding: 0.85rem 2rem; font-size: 1.05rem; font-weight: 800;">
              💾 IŠSAUGOTI NUSTATYMUS ➔
            </button>
          </div>
        </form>
      </div>

      <script>
        function addFaqRow() {
          const container = document.getElementById('faqItemsContainer');
          const count = container.querySelectorAll('.faq-admin-card').length + 1;
          const div = document.createElement('div');
          div.className = 'faq-admin-card';
          div.style.cssText = 'background: rgba(255,255,255,0.02); border: 1px solid var(--border); border-radius: 8px; padding: 1rem; margin-bottom: 1rem; position: relative;';
          div.innerHTML = `
            <button type="button" onclick="this.parentElement.remove()" style="position: absolute; top: 0.75rem; right: 0.75rem; background: rgba(239,68,68,0.2); border: 1px solid rgba(239,68,68,0.4); color: #f87171; width: 26px; height: 26px; border-radius: 6px; cursor: pointer; display: flex; align-items: center; justify-content: center; font-weight: 700;">&times;</button>
            <div style="margin-bottom: 0.6rem; padding-right: 2rem;">
              <label style="display: block; font-size: 0.75rem; font-weight: 700; color: var(--accent); margin-bottom: 0.2rem;">Naujas klausimas #${count}:</label>
              <input type="text" name="faq_q[]" class="form-input" placeholder="Įveskite klausimą..." required style="margin-bottom: 0;">
            </div>
            <div>
              <label style="display: block; font-size: 0.75rem; font-weight: 700; color: var(--muted); margin-bottom: 0.2rem;">Atsakymas:</label>
              <textarea name="faq_a[]" class="form-input" rows="2" placeholder="Įveskite atsakymą..." required style="margin-bottom: 0; font-family: inherit; font-size: 0.85rem;"></textarea>
            </div>
          `;
          container.appendChild(div);
          div.scrollIntoView({ behavior: 'smooth' });
        }
      </script>
    <?php endif; ?>

    <!-- ======================================================= -->
    <!-- 5 TAB: EL. PAŠTO IR SMTP NUSTATYMAI                     -->
    <!-- ======================================================= -->
    <?php if ($currentTab === 'email'): 
      $logContent = file_exists(__DIR__ . '/mail_log.txt') ? file_get_contents(__DIR__ . '/mail_log.txt') : 'Žurnalas kol kas tuščias.';
      $logLines = array_slice(array_reverse(explode("\n", trim($logContent))), 0, 20);
    ?>
      <div style="max-width: 900px; margin: 0 auto;">
        
        <div style="background: rgba(184, 20, 27, 0.08); border: 1px solid rgba(184, 20, 27, 0.3); border-radius: 12px; padding: 1.25rem 1.5rem; margin-bottom: 2rem; display: flex; align-items: flex-start; gap: 1rem;">
          <div style="font-size: 2rem; line-height: 1;">📧</div>
          <div>
            <h2 style="font-size: 1.25rem; font-weight: 800; color: #fff; margin-bottom: 0.25rem;">El. pašto siuntimo ir SMTP nustatymai</h2>
            <p style="color: var(--muted); font-size: 0.88rem; line-height: 1.5; margin: 0;">
              Sukonfigūruokite tiesioginį autentifikuotą Gmail arba kito teikėjo SMTP el. paštą.
              Kai SMTP yra aktyvus, visi laiškai klientams (naujos rezervacijos patvirtinimas, atšaukimas, datos/laiko pakeitimas, dovanų kuponai) ir administratoriui bus išsiunčiami <strong>100% patikimai tiesiai į „Inbox“ (Gautieji)</strong> reprezentatyviu ThrowHouse firminiu dizainu be jokių klaidų.
            </p>
          </div>
        </div>

        <div style="display: grid; grid-template-columns: 1fr; gap: 1.5rem;">
          
          <!-- SMTP NUSTATYMŲ FORMA -->
          <div class="table-wrap" style="padding: 1.5rem;">
            <h3 style="font-size: 1.1rem; font-weight: 800; color: #fff; margin-bottom: 1rem; display: flex; align-items: center; gap: 0.5rem;">
              🔑 SMTP serverio konfigūracija
            </h3>

            <form method="POST">
              <input type="hidden" name="action" value="save_email_settings">

              <div style="margin-bottom: 1.25rem; background: rgba(255,255,255,0.03); padding: 0.85rem 1rem; border-radius: 8px; border: 1px solid var(--border); display: flex; align-items: center; justify-content: space-between;">
                <div>
                  <div style="font-weight: 700; color: #fff; font-size: 0.95rem;">Įjungti autentifikuotą SMTP siuntimą</div>
                  <div style="font-size: 0.8rem; color: var(--muted);">Rekomenduojama įjungti, kad laiškai nebūtų blokuojami Google/Hostinger DMARC apsaugų</div>
                </div>
                <input type="checkbox" name="smtp_enabled" value="1" <?= !empty($emailCfg['smtp_enabled']) ? 'checked' : '' ?> style="width: 20px; height: 20px; accent-color: var(--accent); cursor: pointer;">
              </div>

              <div style="display: grid; grid-template-columns: 2fr 1fr; gap: 1rem; margin-bottom: 1rem;">
                <div>
                  <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--muted); margin-bottom: 0.35rem;">SMTP Serverio adresas (Host):</label>
                  <input type="text" name="smtp_host" class="form-input" value="<?= htmlspecialchars($emailCfg['smtp_host'] ?? 'smtp.gmail.com') ?>" required style="margin-bottom: 0;">
                </div>
                <div>
                  <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--muted); margin-bottom: 0.35rem;">Portas (465 = SSL):</label>
                  <input type="number" name="smtp_port" class="form-input" value="<?= htmlspecialchars($emailCfg['smtp_port'] ?? '465') ?>" required style="margin-bottom: 0;">
                </div>
              </div>

              <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 1rem; margin-bottom: 1.25rem;">
                <div>
                  <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--muted); margin-bottom: 0.35rem;">SMTP Vartotojas / El. paštas:</label>
                  <input type="email" name="smtp_user" class="form-input" value="<?= htmlspecialchars($emailCfg['smtp_user'] ?? 'throwhousee@gmail.com') ?>" required style="margin-bottom: 0;">
                </div>
                <div>
                  <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--muted); margin-bottom: 0.35rem;">
                    SMTP Slaptažodis (arba Google App Password):
                  </label>
                  <input type="password" name="smtp_pass" class="form-input" placeholder="<?= !empty($emailCfg['smtp_pass']) ? '•••••••••••••••• (išsaugotas)' : 'Įveskite 16-os ženklų Google App slaptažodį' ?>" style="margin-bottom: 0;">
                </div>
              </div>

              <div style="margin-bottom: 1.5rem;">
                <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--muted); margin-bottom: 0.35rem;">Administratoriaus el. paštas (gaus pranešimus):</label>
                <input type="email" name="admin_email" class="form-input" value="<?= htmlspecialchars($emailCfg['admin_email'] ?? 'info@throwhouse.lt') ?>" required style="margin-bottom: 0;">
              </div>

              <button type="submit" class="btn btn-primary" style="padding: 0.75rem 1.75rem; font-size: 0.95rem;">
                💾 Išsaugoti SMTP nustatymus
              </button>
            </form>
          </div>

          <!-- GMAIL APP PASSWORD INSTRUKCIJA -->
          <div style="background: rgba(30, 20, 50, 0.6); border: 1px solid rgba(184,20,27,0.25); border-radius: 12px; padding: 1.25rem 1.5rem;">
            <h4 style="color: #b8141b; font-size: 0.95rem; font-weight: 700; margin-top: 0; margin-bottom: 0.5rem; display: flex; align-items: center; gap: 0.5rem;">
              💡 Kaip gauti Gmail programos slaptažodį (užtruks 1 minutę):
            </h4>
            <ol style="margin: 0; padding-left: 1.25rem; font-size: 0.85rem; color: #cbd5e1; line-height: 1.6;">
              <li>Prisijunkite prie savo <strong>throwhousee@gmail.com</strong> Google paskyros ir atidarykite nuorodą: <a href="https://myaccount.google.com/apppasswords" target="_blank" style="color: #b8141b; text-decoration: underline; font-weight: 600;">myaccount.google.com/apppasswords</a></li>
              <li>Jei prašo, įjunkite 2 žingsnių patvirtinimą (2-Step Verification).</li>
              <li>Lauke „App name“ (programos pavadinimas) įrašykite pvz. <strong>ThrowHouse Svetainė</strong> ir spauskite <strong>Create</strong>.</li>
              <li>Google parodys 16-os raidžių slaptažodį (pvz.: <code style="background: rgba(0,0,0,0.3); padding: 2px 6px; border-radius: 4px; color: #4ade80;">abcd efgh ijkl mnop</code>). Nukopijuokite jį, įklijuokite į viršuje esantį lauką <strong>SMTP Slaptažodis</strong> ir paspauskite „Išsaugoti SMTP nustatymus“.</li>
            </ol>
          </div>

          <!-- BANDOMASIS SIUNTIMAS -->
          <div class="table-wrap" style="padding: 1.5rem;">
            <h3 style="font-size: 1.1rem; font-weight: 800; color: #fff; margin-bottom: 0.5rem; display: flex; align-items: center; gap: 0.5rem;">
              🧪 Patikrinti el. pašto siuntimą
            </h3>
            <p style="color: var(--muted); font-size: 0.85rem; margin-bottom: 1rem;">
              Išsiųskite bandomąjį laišką į savo el. paštą, kad įsitikintumėte, jog nustatymai veikia nepriekaištingai:
            </p>

            <form method="POST" style="display: flex; gap: 0.75rem; flex-wrap: wrap;">
              <input type="hidden" name="action" value="send_test_email">
              <input type="email" name="test_email" class="form-input" style="flex: 1; min-width: 250px; margin-bottom: 0;" value="<?= htmlspecialchars($emailCfg['admin_email'] ?? 'info@throwhouse.lt') ?>" placeholder="Gavėjo el. paštas" required>
              <button type="submit" class="btn btn-primary" style="white-space: nowrap; padding: 0.75rem 1.5rem;">
                🚀 Siųsti bandomąjį laišką
              </button>
            </form>
          </div>

          <!-- BANDOMŲJŲ ŠABLONŲ SIUNTIMAS (PATVIRTINIMAS IR ATSILIEPIMAS) -->
          <div class="table-wrap" style="padding: 1.5rem; border: 1px solid rgba(184, 20, 27, 0.4); background: rgba(184, 20, 27, 0.05);">
            <h3 style="font-size: 1.1rem; font-weight: 800; color: #b8141b; margin-bottom: 0.5rem; display: flex; align-items: center; gap: 0.5rem;">
              📬 Išsiųsti oficialių laiškų pavyzdžius (Patvirtinimą ir Google atsiliepimą)
            </h3>
            <p style="color: #cbd5e1; font-size: 0.85rem; margin-bottom: 1rem;">
              Išsiųskite abu sugeneruotus ThrowHouse el. laiškus į nurodytą paštą tiesioginei peržiūrai:
            </p>

            <form method="POST" style="display: flex; gap: 0.75rem; flex-wrap: wrap;">
              <input type="hidden" name="action" value="send_sample_templates">
              <input type="email" name="sample_target_email" class="form-input" style="flex: 1; min-width: 250px; margin-bottom: 0;" value="adrijus.cepulis@gmail.com" placeholder="Jūsų Gmail adresas" required>
              <button type="submit" class="btn btn-primary" style="white-space: nowrap; padding: 0.75rem 1.5rem; background: #b8141b; border-color: #dc2626;">
                🚀 Išsiųsti abu laiškus į Gmail
              </button>
            </form>
          </div>

          <!-- SIUNTIMO ŽURNALAS (LOG) -->
          <div class="table-wrap" style="padding: 1.5rem;">
            <h3 style="font-size: 1.1rem; font-weight: 800; color: #fff; margin-bottom: 0.5rem; display: flex; align-items: center; gap: 0.5rem;">
              📋 Paskutiniai siuntimo įrašai (Žurnalas)
            </h3>
            <div style="background: #050308; border: 1px solid rgba(255,255,255,0.08); border-radius: 8px; padding: 1rem; font-family: monospace; font-size: 0.8rem; color: #94a3b8; max-height: 200px; overflow-y: auto; white-space: pre-wrap; word-break: break-all;">
<?php foreach ($logLines as $line): ?>
<?php if (trim($line) !== ''): ?><?= htmlspecialchars($line) . "\n" ?><?php endif; ?>
<?php endforeach; ?>
            </div>
          </div>

        </div>
      </div>
    <?php endif; ?>

    <!-- ======================================================= -->
    <!-- 6 TAB: OPAY MOKĖJIMŲ VARTAI IR INTEGRACIJA             -->
    <!-- ======================================================= -->
    <?php if ($currentTab === 'opay'): 
      $isOpayOn = !empty($opayCfg['opay_enabled']);
      $isSandbox = !empty($opayCfg['sandbox']);
      $hasKeys = !empty($opayCfg['website_id']) && !empty($opayCfg['signature_password']);
    ?>
      <div style="max-width: 900px; margin: 0 auto;">
        
        <!-- BŪSENOS PRANEŠIMAS -->
        <div style="background: var(--surface); border: 1px solid var(--border); border-radius: 12px; padding: 1.5rem; margin-bottom: 1.5rem; display: flex; align-items: flex-start; gap: 1rem;">
          <div style="font-size: 2.2rem; line-height: 1;">💳</div>
          <div style="flex: 1;">
            <div style="display: flex; align-items: center; justify-content: space-between; gap: 1rem; flex-wrap: wrap;">
              <h2 style="font-size: 1.25rem; font-weight: 800; color: #fff; margin: 0;">OPAY Mokėjimų vartai (El. bankininkystė)</h2>
              <?php if ($isOpayOn && $hasKeys && !$isSandbox): ?>
                <span class="badge badge-success" style="font-size: 0.82rem; padding: 0.35rem 0.85rem;">✓ AKTYVUS (GYVI MOKĖJIMAI)</span>
              <?php elseif ($isOpayOn && $hasKeys && $isSandbox): ?>
                <span class="badge badge-pending" style="font-size: 0.82rem; padding: 0.35rem 0.85rem;">⚠️ TESTINIS REŽIMAS (SANDBOX)</span>
              <?php else: ?>
                <span class="badge" style="background: rgba(255,255,255,0.06); color: var(--muted); border: 1px solid var(--border); font-size: 0.82rem; padding: 0.35rem 0.85rem;">⏸️ IŠJUNGTAS</span>
              <?php endif; ?>
            </div>
            <p style="color: var(--muted); font-size: 0.88rem; line-height: 1.5; margin: 0.5rem 0 0 0;">
              Integruokite tiesioginį atsiskaitymą per Lietuvos bankus (Swedbank, SEB, Revolut, Šiaulių bankas ir kt.) bei mokėjimo korteles.
              Klientui atlikus rezervaciją, jis automatiškai nukreipiamas į OPAY mokėjimų puslapį, o gavus sėkmingą banko patvirtinimą, sistema akimirksniu patvirtina rezervaciją ir išsiunčia reprezentatyvius laiškus.
            </p>
          </div>
        </div>

        <div style="display: grid; grid-template-columns: 1fr; gap: 1.5rem;">
          
          <!-- OPAY NUSTATYMŲ FORMA -->
          <div class="table-wrap" style="padding: 1.5rem;">
            <h3 style="font-size: 1.1rem; font-weight: 800; color: #fff; margin-bottom: 1.25rem; display: flex; align-items: center; gap: 0.5rem;">
              ⚙️ OPAY paskyros rekvizitai
            </h3>

            <form method="POST">
              <input type="hidden" name="action" value="save_opay_settings">

              <div style="margin-bottom: 1rem; background: rgba(255,255,255,0.03); padding: 0.85rem 1rem; border-radius: 8px; border: 1px solid var(--border); display: flex; align-items: center; justify-content: space-between;">
                <div>
                  <div style="font-weight: 700; color: #fff; font-size: 0.95rem;">Aktyvuoti OPAY mokėjimus svetainėje</div>
                  <div style="font-size: 0.8rem; color: var(--muted);">Kai įjungta, registruodami rezervaciją klientai bus nukreipiami į apmokėjimą</div>
                </div>
                <input type="checkbox" name="opay_enabled" value="1" <?= !empty($opayCfg['opay_enabled']) ? 'checked' : '' ?> style="width: 22px; height: 22px; accent-color: var(--accent); cursor: pointer;">
              </div>

              <div style="margin-bottom: 1.25rem; background: rgba(184, 20, 27, 0.08); padding: 0.85rem 1rem; border-radius: 8px; border: 1px solid rgba(184, 20, 27, 0.3); display: flex; align-items: center; justify-content: space-between;">
                <div>
                  <div style="font-weight: 700; color: var(--accent); font-size: 0.95rem;">Testavimo režimas (Sandbox)</div>
                  <div style="font-size: 0.8rem; color: var(--muted);">Pažymėkite TIK jei naudojate OPAY bandomąją aplinką (sandbox-api.opay.eu)</div>
                </div>
                <input type="checkbox" name="sandbox" value="1" <?= !empty($opayCfg['sandbox']) ? 'checked' : '' ?> style="width: 22px; height: 22px; accent-color: var(--accent); cursor: pointer;">
              </div>

              <div style="margin-bottom: 1.25rem;">
                <label style="display: block; font-size: 0.85rem; font-weight: 700; color: #e2e8f0; margin-bottom: 0.35rem;">
                  Svetainės ID (Website ID / Projekto ID):
                </label>
                <input type="text" name="website_id" class="form-input" value="<?= htmlspecialchars($opayCfg['website_id'] ?? '') ?>" placeholder="Pvz.: 8W23U89523 arba Jūsų svetainės kodas iš OPAY" style="margin-bottom: 0;">
                <div style="font-size: 0.78rem; color: var(--muted); margin-top: 0.35rem;">
                  Šį kodą matysite savo OPAY savitarnoje (my.opay.eu) prie savo svetainės.
                </div>
              </div>

              <div style="margin-bottom: 1.5rem;">
                <label style="display: block; font-size: 0.85rem; font-weight: 700; color: #e2e8f0; margin-bottom: 0.35rem;">
                  Pasirašymo slaptažodis (Signature Password):
                </label>
                <input type="password" name="signature_password" class="form-input" placeholder="<?= !empty($opayCfg['signature_password']) ? '•••••••••••••••• (išsaugotas)' : 'Įveskite slaptąjį pasirašymo slaptažodį' ?>" style="margin-bottom: 0;">
                <div style="font-size: 0.78rem; color: var(--muted); margin-top: 0.35rem;">
                  Slaptas raktas, skirtas užtikrinti siunčiamų ir gaunamų banko pranešimų saugumą.
                </div>
              </div>

              <button type="submit" class="btn btn-primary" style="padding: 0.85rem 2rem; font-size: 0.95rem;">
                💾 Išsaugoti OPAY nustatymus
              </button>
            </form>
          </div>

          <!-- INTEGRACIJOS ADRESAI OPAY SISTEMAI -->
          <div class="table-wrap" style="padding: 1.5rem;">
            <h3 style="font-size: 1.1rem; font-weight: 800; color: #fff; margin-bottom: 0.75rem; display: flex; align-items: center; gap: 0.5rem;">
              🔗 Adresai, reikalingi OPAY sistemai
            </h3>
            <p style="color: var(--muted); font-size: 0.85rem; line-height: 1.5; margin-bottom: 1rem;">
              Jeigu OPAY savitarnoje arba vadybininkas prašo nurodyti Jūsų svetainės atsakomojo ryšio adresus (Webhook ir Return URL), nukopijuokite šias nuorodas:
            </p>

            <div style="margin-bottom: 1rem;">
              <label style="display: block; font-size: 0.82rem; font-weight: 700; color: #cbd5e1; margin-bottom: 0.3rem;">
                1. Grįžtamasis adresas (Redirect URL / Return URL):
              </label>
              <div style="display: flex; gap: 0.5rem;">
                <input type="text" readonly class="form-input" id="opayReturnUrl" value="https://throwhouse.lt/opay_return.php" style="margin-bottom: 0; background: #050308; color: #4ade80; font-family: monospace;">
                <button type="button" class="btn btn-secondary" onclick="navigator.clipboard.writeText(document.getElementById('opayReturnUrl').value); alert('Nukopijuota: ' + document.getElementById('opayReturnUrl').value);" style="white-space: nowrap; padding: 0.5rem 1rem;">📋 Kopijuoti</button>
              </div>
            </div>

            <div>
              <label style="display: block; font-size: 0.82rem; font-weight: 700; color: #cbd5e1; margin-bottom: 0.3rem;">
                2. Pranešimų adresas (Webhook / Web Service URL / Callback):
              </label>
              <div style="display: flex; gap: 0.5rem;">
                <input type="text" readonly class="form-input" id="opayCallbackUrl" value="https://throwhouse.lt/opay_callback.php" style="margin-bottom: 0; background: #050308; color: #60a5fa; font-family: monospace;">
                <button type="button" class="btn btn-secondary" onclick="navigator.clipboard.writeText(document.getElementById('opayCallbackUrl').value); alert('Nukopijuota: ' + document.getElementById('opayCallbackUrl').value);" style="white-space: nowrap; padding: 0.5rem 1rem;">📋 Kopijuoti</button>
              </div>
            </div>
          </div>

          <!-- INSTRUKCIJA: KUR RASTI DUOMENIS MY.OPAY.EU -->
          <div class="table-wrap" style="padding: 1.5rem;">
            <h3 style="font-size: 1.1rem; font-weight: 800; color: #fff; margin-bottom: 0.75rem; display: flex; align-items: center; gap: 0.5rem;">
              📖 Kaip rasti šiuos duomenis OPAY savitarnoje (my.opay.eu)?
            </h3>
            <ol style="color: var(--muted); font-size: 0.88rem; line-height: 1.7; padding-left: 1.25rem; margin: 0;">
              <li>Prisijunkite prie savo OPAY savitarnos paskyros: <a href="https://my.opay.eu/" target="_blank" style="color: var(--accent); font-weight: 700;">https://my.opay.eu/</a></li>
              <li>Kairiajame meniu spauskite <strong>„Projektai“</strong> arba <strong>„Svetainės“</strong> (arba „Valdymas ➔ Svetainės“).</li>
              <li>Pasirinkite savo svetainę (ThrowHouse Šiauliai / <code>throwhouse.lt</code>) ir atverkite jos nustatymus.</li>
              <li>Ten matysite:
                <ul style="margin: 0.25rem 0 0.5rem 1.25rem;">
                  <li><strong style="color: #fff;">Svetainės ID (Website ID)</strong> – nukopijuokite jį į viršutinį laukelį.</li>
                  <li><strong style="color: #fff;">Pasirašymo slaptažodį (Signature Password)</strong> – jei jis dar nesukurtas, spauskite „Generuoti slaptažodį“ ir įklijuokite į antrąjį laukelį.</li>
                </ul>
              </li>
              <li>Pažymėkite varnele <strong>„Aktyvuoti OPAY mokėjimus svetainėje“</strong> ir spauskite <strong>„Išsaugoti OPAY nustatymus“</strong>.</li>
            </ol>
          </div>

          <!-- OPAY MOKĖJIMŲ IR CALLBACK ŽURNALAS -->
          <div class="table-wrap" style="padding: 1.5rem;">
            <h3 style="font-size: 1.1rem; font-weight: 800; color: #fff; margin-bottom: 0.5rem; display: flex; align-items: center; gap: 0.5rem;">
              📋 Paskutiniai OPAY operacijų įrašai (Žurnalas)
            </h3>
            <div style="background: #050308; border: 1px solid rgba(255,255,255,0.08); border-radius: 8px; padding: 1rem; font-family: monospace; font-size: 0.8rem; color: #94a3b8; max-height: 250px; overflow-y: auto; white-space: pre-wrap; word-break: break-all;">
<?php if (empty($opayLogLines)): ?>
(Įrašų dar nėra. Kai bus atliktas bandomasis arba gyvas apmokėjimas, čia matysite tikslius serverio pranešimus).
<?php else: ?>
<?php foreach ($opayLogLines as $line): ?>
<?= htmlspecialchars($line) . "\n" ?>
<?php endforeach; ?>
<?php endif; ?>
            </div>
          </div>

        </div>
      </div>
    <?php endif; ?>

    <!-- ======================================================= -->
    <!-- 7 TAB: BARO UŽSAKYMAI (GYVAS STALAS)                    -->
    <!-- ======================================================= -->
    <?php if ($currentTab === 'baras'): ?>
      <div class="table-card" style="margin-bottom: 2rem;">
        <div class="table-head" style="flex-wrap: wrap; gap: 1rem;">
          <div>
            <h3 style="display: flex; align-items: center; gap: 0.6rem;">
              <span>🍿</span> Baro ir užkandžių užsakymai (Gyvas stalas)
              <?php if ($activeBarOrdersCount > 0): ?>
                <span class="badge badge-success" style="animation: pulse 1.5s infinite; font-size: 0.85rem; padding: 0.35rem 0.75rem;">
                  <?= $activeBarOrdersCount ?> nauji apmokėti
                </span>
              <?php endif; ?>
            </h3>
            <p style="font-size: 0.85rem; color: var(--muted); margin-top: 0.25rem;">
              Klientai salėje užsisako per QR kodą telefonu ir apmoka internetu be kasos aparato.
            </p>
          </div>
          <div style="display: flex; gap: 0.75rem; flex-wrap: wrap; align-items: center;">
            <a href="baras_qr.png" download="throwhouse_baras_qr.png" class="btn btn-secondary" style="border: 1px solid rgba(184,20,27,0.4); color: var(--accent);">
              📥 Atsisiųsti QR kodą (PNG)
            </a>
            <a href="baras_qr.php" target="_blank" class="btn btn-primary" style="background: linear-gradient(135deg, #b8141b, #d31b23); font-weight: 800;">
              🖨️ Spausdinti QR stovelius salone ➔
            </a>
            <a href="baras.php" target="_blank" class="btn btn-secondary">
              📱 Kliento meniu (baras.php) ➔
            </a>
          </div>
        </div>

        <!-- Mini informacinė juosta su auto-refresh ir garso nustatymais -->
        <div style="background: rgba(255,255,255,0.02); border-bottom: 1px solid var(--border); padding: 0.85rem 1.5rem; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem; font-size: 0.85rem;">
          <div style="display: flex; align-items: center; gap: 1rem; color: #cbd5e1;">
            <span>Bendrai užsakymų: <strong><?= $totalBarOrdersCount ?></strong></span>
            <span>•</span>
            <span>Apyvarta iš baro: <strong style="color: var(--accent);"><?= number_format($totalBarIncome, 2) ?> €</strong></span>
          </div>
          <div style="display: flex; align-items: center; gap: 1.25rem;">
            <label style="display: flex; align-items: center; gap: 0.4rem; cursor: pointer; color: #cbd5e1;">
              <input type="checkbox" id="barSoundToggle" checked onchange="toggleBarSound(this.checked)">
              <span>🔔 Garso signalas atėjus užsakymui</span>
            </label>
            <div style="display: flex; align-items: center; gap: 0.4rem; color: var(--muted);">
              <span id="barLiveIndicator" style="width: 8px; height: 8px; border-radius: 50%; background: #22c55e; display: inline-block; box-shadow: 0 0 6px #22c55e;"></span>
              <span>Atnaujinama kas 10s</span>
            </div>
            <button type="button" class="btn btn-secondary" onclick="window.location.reload()" style="padding: 0.3rem 0.7rem; font-size: 0.8rem;">
              🔄 Atnaujinti dabar
            </button>
          </div>
        </div>

        <div style="overflow-x: auto;">
          <table>
            <thead>
              <tr>
                <th>Užsakymo Nr.</th>
                <th>Data / Laikas</th>
                <th>Klientas (Vardas, pavardė)</th>
                <th>Užsakytos prekės</th>
                <th>Suma</th>
                <th>Statusas</th>
                <th>Veiksmai</th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($barOrders)): ?>
                <tr>
                  <td colspan="7" style="text-align: center; padding: 3rem; color: var(--muted);">
                    Kol kas baro užsakymų nėra. Atsispausdinkite QR stovelius ir pastatykite poilsio erdvėje bei prie takelių!
                  </td>
                </tr>
              <?php else: ?>
                <?php foreach ($barOrders as $ord): 
                  $st = $ord['status'] ?? '';
                  $isPaid = ($st === 'Apmokėta');
                  $isDelivered = ($st === 'Atiduota');
                  $isPending = ($st === 'Laukiama apmokėjimo');
                  $isCancelled = (strpos($st, 'Atšaukta') !== false);
                ?>
                  <tr style="<?= $isPaid ? 'background: rgba(34, 197, 94, 0.08); font-weight: 600;' : '' ?>">
                    <td>
                      <span style="font-family: monospace; font-size: 0.95rem; font-weight: 800; color: <?= $isPaid ? '#4ade80' : 'var(--accent)' ?>;">
                        <?= htmlspecialchars($ord['order_nr']) ?>
                      </span>
                    </td>
                    <td>
                      <div style="font-size: 0.88rem; color: #fff;"><?= htmlspecialchars(date('Y-m-d', strtotime($ord['created_at'] ?? 'now'))) ?></div>
                      <div style="font-size: 0.78rem; color: var(--muted);"><?= htmlspecialchars(date('H:i:s', strtotime($ord['created_at'] ?? 'now'))) ?></div>
                    </td>
                    <td>
                      <div style="font-weight: 700; color: #fff; font-size: 0.95rem;"><?= htmlspecialchars($ord['client_name'] ?? '—') ?></div>
                      <?php if (!empty($ord['client_location']) && $ord['client_location'] !== 'Salėje'): ?>
                        <span style="display: inline-block; background: rgba(184,20,27,0.15); border: 1px solid rgba(184,20,27,0.3); color: var(--accent); padding: 0.15rem 0.45rem; border-radius: 6px; font-weight: 700; font-size: 0.75rem; margin-top: 3px;">
                          📍 <?= htmlspecialchars($ord['client_location']) ?>
                        </span>
                      <?php endif; ?>
                    </td>
                    <td>
                      <div style="display: flex; flex-direction: column; gap: 0.25rem; font-size: 0.88rem;">
                        <?php foreach (($ord['items'] ?? []) as $it): ?>
                          <div style="display: flex; align-items: center; gap: 0.35rem;">
                            <?php if (!empty($it['image']) && file_exists(__DIR__ . '/' . $it['image'])): ?>
                              <img src="<?= htmlspecialchars($it['image']) ?>" alt="" style="width: 24px; height: 24px; object-fit: contain; border-radius: 4px; background: rgba(255,255,255,0.05);">
                            <?php else: ?>
                              <span><?= htmlspecialchars($it['icon'] ?? '🥤') ?></span>
                            <?php endif; ?>
                            <span style="color: #fff;"><?= htmlspecialchars($it['name']) ?></span>
                            <span style="background: rgba(255,255,255,0.08); border-radius: 4px; padding: 0.1rem 0.35rem; font-size: 0.75rem; font-weight: 700;">× <?= (int)$it['qty'] ?></span>
                          </div>
                        <?php endforeach; ?>
                        <?php if (!empty($ord['client_notes'])): ?>
                          <div style="margin-top: 0.35rem; font-size: 0.8rem; color: #fbbf24; background: rgba(184,20,27,0.1); border-left: 2px solid #fbbf24; padding: 0.2rem 0.45rem; border-radius: 4px;">
                            💬 Pastaba: <?= htmlspecialchars($ord['client_notes']) ?>
                          </div>
                        <?php endif; ?>
                      </div>
                    </td>
                    <td>
                      <span style="font-family: 'Outfit', sans-serif; font-size: 1.15rem; font-weight: 800; color: var(--accent);">
                        <?= htmlspecialchars($ord['total_amount'] ?? '0.00 €') ?>
                      </span>
                    </td>
                    <td>
                      <?php if ($isPaid): ?>
                        <span class="badge badge-success" style="box-shadow: 0 0 10px rgba(34,197,94,0.4); font-size: 0.82rem; padding: 0.35rem 0.65rem;">
                          ✅ Apmokėta (Ruošti)
                        </span>
                      <?php elseif ($isDelivered): ?>
                        <span class="badge" style="background: rgba(148, 163, 184, 0.15); color: #cbd5e1; border: 1px solid rgba(148, 163, 184, 0.3);">
                          ✔️ Atiduota
                        </span>
                      <?php elseif ($isPending): ?>
                        <span class="badge badge-pending">
                          ⏳ Laukiama apmokėjimo
                        </span>
                      <?php elseif ($isCancelled): ?>
                        <span class="badge badge-canceled">
                          ✕ Atšaukta
                        </span>
                      <?php else: ?>
                        <span class="badge badge-pending"><?= htmlspecialchars($st) ?></span>
                      <?php endif; ?>
                    </td>
                    <td>
                      <div style="display: flex; gap: 0.4rem; flex-wrap: wrap;">
                        <?php if ($isPaid): ?>
                          <form method="POST" style="display:inline;">
                            <input type="hidden" name="action" value="update_bar_order_status">
                            <input type="hidden" name="order_nr" value="<?= htmlspecialchars($ord['order_nr']) ?>">
                            <input type="hidden" name="new_status" value="Atiduota">
                            <button type="submit" class="btn btn-success" style="padding: 0.35rem 0.75rem; font-size: 0.82rem; font-weight: 800;">
                              ✔️ Atiduota
                            </button>
                          </form>
                        <?php endif; ?>

                        <?php if (!$isCancelled && !$isDelivered): ?>
                          <form method="POST" style="display:inline;" onsubmit="return confirm('Ar tikrai norite atšaukti šį užsakymą?');">
                            <input type="hidden" name="action" value="update_bar_order_status">
                            <input type="hidden" name="order_nr" value="<?= htmlspecialchars($ord['order_nr']) ?>">
                            <input type="hidden" name="new_status" value="Atšaukta">
                            <button type="submit" class="btn btn-secondary" style="padding: 0.35rem 0.55rem; font-size: 0.78rem;">
                              ✕
                            </button>
                          </form>
                        <?php endif; ?>

                        <form method="POST" style="display:inline;" onsubmit="return confirm('Ar tikrai ištrinti užsakymą <?= htmlspecialchars($ord['order_nr']) ?> visiškai?');">
                          <input type="hidden" name="action" value="delete_bar_order">
                          <input type="hidden" name="order_nr" value="<?= htmlspecialchars($ord['order_nr']) ?>">
                          <button type="submit" class="btn btn-danger" style="padding: 0.35rem 0.55rem; font-size: 0.78rem;" title="Ištrinti užsakymą">
                            🗑️
                          </button>
                        </form>
                      </div>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    <?php endif; ?>

    <!-- ======================================================= -->
    <!-- 8 TAB: BARO PREKIŲ VALDYMAS                             -->
    <!-- ======================================================= -->
    <?php if ($currentTab === 'baras_prekes'): ?>
      <div style="display: grid; grid-template-columns: 360px 1fr; gap: 1.5rem; align-items: flex-start;">
        
        <!-- KAIRĖJE: NAUJOS PREKĖS PRIDĖJIMAS -->
        <div class="table-card" style="padding: 1.5rem;">
          <h3 style="font-family: 'Outfit', sans-serif; font-size: 1.2rem; color: #fff; margin-bottom: 0.5rem; display: flex; align-items: center; gap: 0.5rem;">
            <span>➕</span> Pridėti naują prekę
          </h3>
          <p style="font-size: 0.85rem; color: var(--muted); margin-bottom: 1.25rem;">
            Įveskite prekę, kuri bus rodoma klientams nuskenavus QR kodą.
          </p>

          <form method="POST" enctype="multipart/form-data">
            <input type="hidden" name="action" value="add_bar_product">

            <div style="margin-bottom: 0.85rem;">
              <label style="display: block; font-size: 0.82rem; font-weight: 700; color: #cbd5e1; margin-bottom: 0.3rem;">
                Pavadinimas (su tūriu / svoriu):
              </label>
              <input type="text" name="prod_name" class="form-input" placeholder="pvz. Pepsi 0.5L arba Nachos 150g" required style="margin-bottom: 0;">
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 0.75rem; margin-bottom: 0.85rem;">
              <div>
                <label style="display: block; font-size: 0.82rem; font-weight: 700; color: #cbd5e1; margin-bottom: 0.3rem;">
                  Kategorija:
                </label>
                <select name="prod_category" class="form-input" style="margin-bottom: 0;">
                  <option value="Gėrimai">🥤 Gėrimai</option>
                  <option value="Užkandžiai">🍿 Užkandžiai</option>
                </select>
              </div>

              <div>
                <label style="display: block; font-size: 0.82rem; font-weight: 700; color: #cbd5e1; margin-bottom: 0.3rem;">
                  Kaina (€):
                </label>
                <input type="number" step="0.10" min="0.50" max="100.00" name="prod_price" class="form-input" placeholder="2.50" required style="margin-bottom: 0;">
              </div>
            </div>

            <div style="margin-bottom: 0.85rem;">
              <label style="display: block; font-size: 0.82rem; font-weight: 700; color: #cbd5e1; margin-bottom: 0.3rem;">
                📸 Prekės nuotrauka (rekomenduojama):
              </label>
              <input type="file" name="prod_image" accept="image/jpeg,image/png,image/webp,image/gif" class="form-input" style="padding: 0.45rem; font-size: 0.82rem; margin-bottom: 0; background: rgba(255,255,255,0.03);">
              <span style="font-size: 0.72rem; color: var(--muted); display: block; margin-top: 0.25rem;">
                JPG, PNG arba WEBP iki 8MB. Jei neįkelsite, bus rodoma pasirinkta ikona.
              </span>
            </div>

            <div style="margin-bottom: 1.25rem;">
              <label style="display: block; font-size: 0.82rem; font-weight: 700; color: #cbd5e1; margin-bottom: 0.3rem;">
                Atsarginė ikona (emodži):
              </label>
              <div style="display: flex; gap: 0.4rem; align-items: center;">
                <input type="text" name="prod_icon" id="newProdIcon" class="form-input" value="🥤" style="width: 70px; text-align: center; font-size: 1.3rem; margin-bottom: 0;">
                <div style="display: flex; gap: 0.25rem; flex-wrap: wrap;">
                  <button type="button" class="btn btn-secondary" onclick="document.getElementById('newProdIcon').value='🥤'" style="padding: 0.3rem 0.5rem;">🥤</button>
                  <button type="button" class="btn btn-secondary" onclick="document.getElementById('newProdIcon').value='⚡'" style="padding: 0.3rem 0.5rem;">⚡</button>
                  <button type="button" class="btn btn-secondary" onclick="document.getElementById('newProdIcon').value='💧'" style="padding: 0.3rem 0.5rem;">💧</button>
                  <button type="button" class="btn btn-secondary" onclick="document.getElementById('newProdIcon').value='🧃'" style="padding: 0.3rem 0.5rem;">🧃</button>
                  <button type="button" class="btn btn-secondary" onclick="document.getElementById('newProdIcon').value='🍿'" style="padding: 0.3rem 0.5rem;">🍿</button>
                  <button type="button" class="btn btn-secondary" onclick="document.getElementById('newProdIcon').value='🥔'" style="padding: 0.3rem 0.5rem;">🥔</button>
                  <button type="button" class="btn btn-secondary" onclick="document.getElementById('newProdIcon').value='🍫'" style="padding: 0.3rem 0.5rem;">🍫</button>
                  <button type="button" class="btn btn-secondary" onclick="document.getElementById('newProdIcon').value='🥜'" style="padding: 0.3rem 0.5rem;">🥜</button>
                </div>
              </div>
            </div>

            <button type="submit" class="btn btn-primary" style="width: 100%; justify-content: center; padding: 0.8rem;">
              + Pridėti prekę į meniu
            </button>
          </form>
        </div>

        <!-- DEŠINĖJE: ESAMŲ PREKIŲ SĄRAŠAS IR REDAGAVIMAS -->
        <div class="table-card">
          <div class="table-head">
            <h3>🥤 Baro asortimentas (<?= count($barProducts) ?> prekių)</h3>
            <span style="font-size: 0.85rem; color: var(--muted);">Nuotraukos iškart matomos klientų telefone</span>
          </div>

          <div style="overflow-x: auto;">
            <table>
              <thead>
                <tr>
                  <th style="width: 80px; text-align: center;">Nuotrauka</th>
                  <th>Pavadinimas</th>
                  <th>Kategorija</th>
                  <th>Kaina (€)</th>
                  <th>Būsena</th>
                  <th style="text-align: right;">Veiksmai</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($barProducts as $bp): 
                  $isActive = !empty($bp['active']);
                ?>
                  <tr style="<?= !$isActive ? 'opacity: 0.55; background: rgba(0,0,0,0.2);' : '' ?>">
                    <td style="text-align: center; vertical-align: middle;">
                      <?php if (!empty($bp['image']) && file_exists(__DIR__ . '/' . $bp['image'])): ?>
                        <div style="display: flex; justify-content: center;">
                          <img src="<?= htmlspecialchars($bp['image']) ?>" alt="<?= htmlspecialchars($bp['name']) ?>" style="width: 48px; height: 48px; object-fit: contain; background: rgba(255,255,255,0.04); border: 1px solid var(--border); border-radius: 8px; display: block;">
                        </div>
                      <?php else: ?>
                        <div style="font-size: 1.6rem; line-height: 1;"><?= htmlspecialchars($bp['icon'] ?? '🥤') ?></div>
                      <?php endif; ?>
                      
                      <div style="display: flex; gap: 3px; justify-content: center; margin-top: 4px;">
                        <form method="POST" enctype="multipart/form-data" style="display: inline;">
                          <input type="hidden" name="action" value="upload_bar_product_image">
                          <input type="hidden" name="prod_id" value="<?= htmlspecialchars($bp['id']) ?>">
                          <label class="btn btn-secondary" style="padding: 2px 6px; font-size: 0.68rem; cursor: pointer;" title="Įkelti ar pakeisti nuotrauką">
                            📷 <?= !empty($bp['image']) ? 'Keisti' : 'Įkelti' ?>
                            <input type="file" name="prod_image" accept="image/*" onchange="this.form.submit()" style="display: none;">
                          </label>
                        </form>
                        <?php if (!empty($bp['image'])): ?>
                          <form method="POST" style="display: inline;" onsubmit="return confirm('Ar tikrai norite pašalinti šios prekės nuotrauką?');">
                            <input type="hidden" name="action" value="upload_bar_product_image">
                            <input type="hidden" name="prod_id" value="<?= htmlspecialchars($bp['id']) ?>">
                            <input type="hidden" name="remove_image" value="1">
                            <button type="submit" class="btn btn-secondary" style="padding: 2px 5px; font-size: 0.68rem; color: #f87171;" title="Pašalinti nuotrauką">✕</button>
                          </form>
                        <?php endif; ?>
                      </div>
                    </td>
                    <td>
                      <strong style="color: #fff; font-size: 0.95rem;"><?= htmlspecialchars($bp['name']) ?></strong>
                    </td>
                    <td>
                      <span class="badge" style="background: rgba(255,255,255,0.06); color: #cbd5e1;">
                        <?= htmlspecialchars($bp['category'] ?? 'Gėrimai') ?>
                      </span>
                    </td>
                    <td>
                      <form method="POST" style="display: inline-flex; align-items: center; gap: 0.35rem;">
                        <input type="hidden" name="action" value="edit_bar_product">
                        <input type="hidden" name="prod_id" value="<?= htmlspecialchars($bp['id']) ?>">
                        <input type="hidden" name="prod_name" value="<?= htmlspecialchars($bp['name']) ?>">
                        <input type="hidden" name="prod_category" value="<?= htmlspecialchars($bp['category']) ?>">
                        <input type="hidden" name="prod_icon" value="<?= htmlspecialchars($bp['icon'] ?? '🥤') ?>">
                        <input type="number" step="0.10" min="0.10" max="100.00" name="prod_price" value="<?= number_format($bp['price'], 2, '.', '') ?>" class="form-input" style="width: 80px; margin-bottom: 0; padding: 0.3rem 0.5rem; font-family: monospace; font-size: 0.9rem; font-weight: 700;">
                        <button type="submit" class="btn btn-secondary" title="Išsaugoti kainą" style="padding: 0.3rem 0.6rem; font-size: 0.8rem;">💾</button>
                      </form>
                    </td>
                    <td>
                      <?php if ($isActive): ?>
                        <span class="badge badge-success">✓ Yra sandėlyje</span>
                      <?php else: ?>
                        <span class="badge badge-canceled">✕ Išparduota</span>
                      <?php endif; ?>
                    </td>
                    <td style="text-align: right;">
                      <div style="display: inline-flex; gap: 0.35rem;">
                        <form method="POST" style="display: inline;">
                          <input type="hidden" name="action" value="toggle_bar_product">
                          <input type="hidden" name="prod_id" value="<?= htmlspecialchars($bp['id']) ?>">
                          <button type="submit" class="btn btn-secondary" style="padding: 0.35rem 0.65rem; font-size: 0.8rem;">
                            <?= $isActive ? 'Išjungti' : 'Įjungti' ?>
                          </button>
                        </form>

                        <form method="POST" style="display: inline;" onsubmit="return confirm('Ar tikrai norite pašalinti prekę „<?= htmlspecialchars($bp['name']) ?>“ iš meniu?');">
                          <input type="hidden" name="action" value="delete_bar_product">
                          <input type="hidden" name="prod_id" value="<?= htmlspecialchars($bp['id']) ?>">
                          <button type="submit" class="btn btn-danger" style="padding: 0.35rem 0.65rem; font-size: 0.8rem;" title="Ištrinti prekę">
                            🗑️
                          </button>
                        </form>
                      </div>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>

      </div>
    <?php endif; ?>

    <!-- MODALINIS LANGAS: REZERVACIJOS REDAGAVIMAS -->
    <div id="editModal" class="modal-overlay">
      <div class="modal-box">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1.25rem;">
          <h3 style="font-family: 'Outfit'; font-size: 1.25rem;">✏️ Redaguoti rezervaciją</h3>
          <button onclick="closeEditModal()" style="background:none; border:none; color:var(--muted); font-size:1.5rem; cursor:pointer;">✕</button>
        </div>

        <form method="POST">
          <input type="hidden" name="action" value="edit_reservation">
          <input type="hidden" name="redirect_tab" value="<?= htmlspecialchars($currentTab) ?>">
          <input type="hidden" name="redirect_date" id="e_redirect_date" value="<?= htmlspecialchars($initialSelectedDate) ?>">
          <input type="hidden" name="edit_id" id="e_id">

          <div style="display:grid; grid-template-columns: 1fr 1fr; gap:0.75rem; margin-bottom: 0.75rem;">
            <div>
              <label style="display:block; font-size:0.8rem; color:var(--muted); margin-bottom:0.2rem;">Kliento vardas:</label>
              <input type="text" name="e_name" id="e_name" class="form-input" required style="margin-bottom:0;">
            </div>
            <div>
              <label style="display:block; font-size:0.8rem; color:var(--muted); margin-bottom:0.2rem;">Telefonas:</label>
              <input type="text" name="e_phone" id="e_phone" class="form-input" style="margin-bottom:0;">
            </div>
          </div>

          <div style="margin-bottom: 0.75rem;">
            <label style="display:block; font-size:0.8rem; color:var(--muted); margin-bottom:0.2rem;">El. paštas:</label>
            <input type="email" name="e_email" id="e_email" class="form-input" style="margin-bottom:0;">
          </div>

          <div style="display:grid; grid-template-columns: 1fr 1fr; gap:0.75rem; margin-bottom: 0.75rem;">
            <div>
              <label style="display:block; font-size:0.8rem; color:var(--muted); margin-bottom:0.2rem;">Pramoga:</label>
              <select name="e_activity" id="e_activity" class="form-input" style="margin-bottom:0;" onchange="updateEditLaneVisibility()">
                <option value="Pykčio kambarys">Pykčio kambarys</option>
                <option value="Kirvių mėtymas">Kirvių mėtymas</option>
                <option value="KOMBO paketas">KOMBO paketas</option>
                <option value="Uždarytas laikas (Visos pramogos)">Uždarytas laikas (Visos)</option>
              </select>
            </div>
            <div id="e_lane_box">
              <label style="display:block; font-size:0.8rem; color:var(--muted); margin-bottom:0.2rem;">Takelis:</label>
              <select name="e_lane" id="e_lane" class="form-input" style="margin-bottom:0;">
                <option value="">Nėra</option>
                <option value="Takelis 1">Takelis 1</option>
                <option value="Takelis 2">Takelis 2</option>
                <option value="Visi takeliai">Visi takeliai</option>
              </select>
            </div>
          </div>

          <div style="display:grid; grid-template-columns: 1fr 1fr; gap:0.75rem; margin-bottom: 0.75rem;">
            <div>
              <label style="display:block; font-size:0.8rem; color:var(--muted); margin-bottom:0.2rem;">Data (YYYY-MM-DD):</label>
              <input type="date" name="e_date" id="e_date" class="form-input" required style="margin-bottom:0;">
            </div>
            <div>
              <label style="display:block; font-size:0.8rem; color:var(--muted); margin-bottom:0.2rem;">Laikas (valanda):</label>
              <select name="e_time" id="e_time" class="form-input" required style="margin-bottom:0;"></select>
            </div>
          </div>

          <div style="display:grid; grid-template-columns: 1fr 1fr 1fr; gap:0.75rem; margin-bottom: 1.25rem;">
            <div>
              <label style="display:block; font-size:0.8rem; color:var(--muted); margin-bottom:0.2rem;">Dalyviai:</label>
              <input type="number" name="e_count" id="e_count" min="1" max="50" class="form-input" style="margin-bottom:0;">
            </div>
            <div>
              <label style="display:block; font-size:0.8rem; color:var(--muted); margin-bottom:0.2rem;">Kaina:</label>
              <input type="text" name="e_price" id="e_price" class="form-input" style="margin-bottom:0;">
            </div>
            <div>
              <label style="display:block; font-size:0.8rem; color:var(--muted); margin-bottom:0.2rem;">Būsena:</label>
              <select name="e_status" id="e_status" class="form-input" style="margin-bottom:0;">
                <option value="Gauta">Gauta</option>
                <option value="Patvirtinta">Patvirtinta</option>
                <option value="Įvykusi">Įvykusi</option>
                <option value="Atšaukta">Atšaukta</option>
                <option value="Uždaryta">Uždaryta</option>
              </select>
            </div>
          </div>

          <button type="submit" class="btn btn-primary" style="width: 100%; justify-content: center;">
            💾 Išsaugoti pakeitimus ➔
          </button>
        </form>
      </div>
    </div>

  </div>

  <!-- KALENDORIAUS JAVASCRIPT VALDIKLIS -->
  <script>
    const ALL_RESERVATIONS = <?= json_encode($reservations, JSON_UNESCAPED_UNICODE) ?>;
    const ADMIN_SITE_SETTINGS = <?= json_encode($adminSiteSettings, JSON_UNESCAPED_UNICODE) ?>;

    function getWorkingHoursForDate(d, settings) {
      if (!d) d = new Date();
      if (typeof d === 'string') {
        d = new Date(d.includes('T') ? d : d + 'T00:00:00');
      }
      const yyyy = d.getFullYear();
      const mm = String(d.getMonth() + 1).padStart(2, '0');
      const dd = String(d.getDate()).padStart(2, '0');
      const iso = `${yyyy}-${mm}-${dd}`;
      const dayOfWeek = String(d.getDay());

      const s = settings || ADMIN_SITE_SETTINGS || {};
      const sched = s.schedule || null;

      if (sched && sched.custom_dates && sched.custom_dates[iso]) {
        const cd = sched.custom_dates[iso];
        return {
          enabled: cd.enabled !== false,
          start: Number(cd.start ?? 16),
          end: Number(cd.end ?? 22),
          is_custom: true
        };
      }

      if (sched && sched.days && sched.days[dayOfWeek]) {
        const sd = sched.days[dayOfWeek];
        return {
          enabled: sd.enabled !== false,
          start: Number(sd.start ?? 16),
          end: Number(sd.end ?? 22),
          is_custom: false
        };
      }

      if (dayOfWeek === '0') return { enabled: true, start: 9, end: 20, is_custom: false };
      if (dayOfWeek === '5' || dayOfWeek === '6') return { enabled: true, start: 9, end: 24, is_custom: false };
      return { enabled: true, start: 16, end: 22, is_custom: false };
    }
    
    // Datos normalizavimo funkcija
    function getIso(r) {
      if (r.iso_date && /^\d{4}-\d{2}-\d{2}$/.test(r.iso_date)) return r.iso_date;
      if (r.date && /^\d{4}-\d{2}-\d{2}$/.test(r.date)) return r.date;
      if (r.date) {
        const months = {
          'sausio':'01','vasario':'02','kovo':'03','balandžio':'04','gegužės':'05',
          'birželio':'06','liepos':'07','rugpjūčio':'08','rugsėjo':'09','spalio':'10',
          'lapkričio':'11','gruodžio':'12'
        };
        const m = r.date.match(/(\d{4})\s*m\.\s*(\S+)\s*(\d{1,2})\s*d\./i);
        if (m) {
          const y = m[1];
          const mon = months[m[2].toLowerCase()] || '01';
          const d = String(m[3]).padStart(2, '0');
          return `${y}-${mon}-${d}`;
        }
      }
      return '';
    }

    // Papildome objektus normalizuota data
    ALL_RESERVATIONS.forEach(r => { r.computed_iso = getIso(r); });

    // Pagalbinė funkcija: ar įrašas yra administratoriaus uždarytas laikas (nedirbame blokas)
    function isBlockItem(r) {
      if (!r) return false;
      if (r.is_block) return true;
      if (r.status === 'Uždaryta') return true;
      if (String(r.id || '').startsWith('BLOCK-')) return true;
      const act = String(r.activity || '').toLowerCase();
      if (act.includes('uždaryt')) return true;
      const name = String(r.name || '').toLowerCase();
      if (name.includes('uždarytas') || name.includes('nedirbame')) return true;
      return false;
    }

    const LT_MONTHS_NAMES = [
      'Sausis', 'Vasaris', 'Kovas', 'Balandis', 'Gegužė', 'Birželis',
      'Liepa', 'Rugpjūtis', 'Rugsėjis', 'Spalis', 'Lapkritis', 'Gruodis'
    ];
    const LT_WEEKDAYS = ['Sekmadienis', 'Pirmadienis', 'Antradienis', 'Trečiadienis', 'Ketvirtadienis', 'Penktadienis', 'Šeštadienis'];

    let selectedIsoDate = "<?= htmlspecialchars($initialSelectedDate) ?>";
    let adminCalDate = new Date();
    if (selectedIsoDate && /^\d{4}-\d{2}-\d{2}$/.test(selectedIsoDate)) {
      const p = selectedIsoDate.split('-');
      adminCalDate = new Date(parseInt(p[0], 10), parseInt(p[1], 10) - 1, 1);
    }

    // Mėnesio perjungimas
    function adminPrevMonth() {
      adminCalDate.setMonth(adminCalDate.getMonth() - 1);
      renderAdminCalendar();
    }
    function adminNextMonth() {
      adminCalDate.setMonth(adminCalDate.getMonth() + 1);
      renderAdminCalendar();
    }
    function adminGoToday() {
      adminCalDate = new Date();
      const todayIso = adminCalDate.toISOString().split('T')[0];
      selectDate(todayIso);
    }

    function renderAdminCalendar() {
      const grid = document.getElementById('adminCalGrid');
      if (!grid) return;
      grid.innerHTML = '';

      const y = adminCalDate.getFullYear();
      const m = adminCalDate.getMonth();

      document.getElementById('adminCalMonthLabel').textContent = `${LT_MONTHS_NAMES[m]} ${y}`;

      const firstDay = new Date(y, m, 1);
      let startOffset = firstDay.getDay() - 1;
      if (startOffset === -1) startOffset = 6;

      const daysInMonth = new Date(y, m + 1, 0).getDate();
      const todayIso = (new Date()).toISOString().split('T')[0];

      // Tušti langeliai mėnesio pradžiai
      for (let i = 0; i < startOffset; i++) {
        const blank = document.createElement('div');
        blank.className = 'cal-day-cell other-month';
        grid.appendChild(blank);
      }

      for (let day = 1; day <= daysInMonth; day++) {
        const iso = `${y}-${String(m + 1).padStart(2, '0')}-${String(day).padStart(2, '0')}`;
        const cell = document.createElement('div');
        cell.className = 'cal-day-cell';
        if (iso === selectedIsoDate) cell.classList.add('active');
        if (iso === todayIso) cell.classList.add('today');

        // Rezervacijos šiai dienai (ne atšauktos)
        const dayBookings = ALL_RESERVATIONS.filter(r => r.computed_iso === iso && r.status !== 'Atšaukta');

        let badgesHtml = '';
        if (dayBookings.length > 0) {
          const blocks = dayBookings.filter(r => isBlockItem(r));
          const realBookings = dayBookings.filter(r => !isBlockItem(r));

          // Klientų rezervacijos (TIK JEI YRA TIKRŲ REZERVACIJŲ!)
          if (realBookings.length > 0) {
            let hasRage = realBookings.some(r => (r.activity || '').includes('Pykčio'));
            let hasAxe = realBookings.some(r => (r.activity || '').includes('Kirvių'));
            let hasKombo = realBookings.some(r => (r.activity || '').includes('KOMBO'));

            badgesHtml += `<span class="cal-badge-pill pill-total">${realBookings.length} rez.</span>`;
            if (hasRage) badgesHtml += `<span class="cal-badge-pill pill-rage">💥 Pyktis</span>`;
            if (hasAxe) badgesHtml += `<span class="cal-badge-pill pill-axe">🪓 Kirviai</span>`;
            if (hasKombo) badgesHtml += `<span class="cal-badge-pill pill-kombo">⚡ KOMBO</span>`;
          }

          // Uždaryti laikai / Nedirbame rodomi atskirai (neskaičiuojami prie bendro "X rez." skaičiaus)
          if (blocks.length > 0) {
            badgesHtml += `<span class="cal-badge-pill" style="background:rgba(239,68,68,0.25); color:#fca5a5; border:1px solid rgba(239,68,68,0.4);">🔒 ${blocks.length >= 7 ? 'Nedirbame' : blocks.length + ' val. nedirbame'}</span>`;
          }
        }

        cell.innerHTML = `
          <div class="cal-day-num">${day}</div>
          <div class="cal-day-badges">${badgesHtml}</div>
        `;

        cell.onclick = () => { selectDate(iso); };
        grid.appendChild(cell);
      }
    }

    function selectDate(iso) {
      selectedIsoDate = iso;
      const parts = iso.split('-');
      if (parts.length === 3) {
        adminCalDate = new Date(parseInt(parts[0]), parseInt(parts[1]) - 1, 1);
      }
      const bDate = document.getElementById('dayBlockDate');
      const uDate = document.getElementById('dayUnblockDate');
      if (bDate) bDate.value = iso;
      if (uDate) uDate.value = iso;

      renderAdminCalendar();
      renderDaySchedule(iso);
    }

    function renderDaySchedule(iso) {
      const titleEl = document.getElementById('scheduleDateTitle');
      const subEl = document.getElementById('scheduleDateSubtitle');
      const hourlyEl = document.getElementById('hourlyGrid');
      const listEl = document.getElementById('dayBookingsList');
      if (!titleEl || !hourlyEl) return;

      const d = new Date(iso + 'T00:00:00');
      const weekday = LT_WEEKDAYS[d.getDay()];
      titleEl.textContent = `📅 ${iso} (${weekday})`;

      const dayBookings = ALL_RESERVATIONS.filter(r => r.computed_iso === iso);
      const activeBookings = dayBookings.filter(r => r.status !== 'Atšaukta');

      const blocks = activeBookings.filter(r => isBlockItem(r));
      const clientBookings = activeBookings.filter(r => !isBlockItem(r));

      let dayTotal = 0;
      clientBookings.forEach(r => {
        dayTotal += parseInt((r.price || '0').replace(/[^0-9]/g, '')) || 0;
      });

      subEl.innerHTML = `
        <span style="color:#60a5fa; font-weight:600;">Klientų rezervacijos: ${clientBookings.length}</span>
        ${blocks.length > 0 ? ` • <span style="color:#f87171; font-weight:600;">🔒 Nedirbame: ${blocks.length} val.</span>` : ''}
        • <span style="color:var(--accent);">Numatoma apyvarta: ${dayTotal} €</span>
      `;

      // Nustatome darbo valandas pagal nustatymus (savaitės diena arba konkrečios datos išimtis):
      const wh = getWorkingHoursForDate(d, ADMIN_SITE_SETTINGS);
      const isDayEnabled = !!wh.enabled && wh.end > wh.start;
      let startH = isDayEnabled ? wh.start : 0;
      let endH = isDayEnabled ? Math.max(startH, wh.end - 1) : -1;

      // Atnaujiname formos laukelius dienos darbo laikui keisti:
      const badge = document.getElementById('dayHoursBadge');
      if (badge) {
        if (isDayEnabled) {
          badge.textContent = `${String(wh.start).padStart(2, '0')}:00 – ${String(wh.end).padStart(2, '0')}:00 val.`;
          badge.style.color = '';
        } else {
          badge.textContent = `Nedirbame (pagal grafiką)`;
          badge.style.color = '#f87171';
        }
      }

      const customBadge = document.getElementById('dayHoursCustomBadge');
      if (customBadge) customBadge.style.display = wh.is_custom ? 'inline-block' : 'none';

      const resetForm = document.getElementById('formResetHours');
      if (resetForm) resetForm.style.display = wh.is_custom ? 'inline-block' : 'none';

      const resetDateInput = document.getElementById('resetTargetDate');
      if (resetDateInput) resetDateInput.value = iso;

      const targetDateInput = document.getElementById('targetDateVal');
      if (targetDateInput) targetDateInput.value = iso;

      const targetDowInput = document.getElementById('targetDowVal');
      if (targetDowInput) targetDowInput.value = d.getDay();

      const selStart = document.getElementById('selHoursStart');
      const selEnd = document.getElementById('selHoursEnd');
      const defaultStartVal = isDayEnabled ? wh.start : 9;
      const defaultEndVal = isDayEnabled ? wh.end : 24;
      if (selStart && selEnd) {
        selStart.innerHTML = '';
        selEnd.innerHTML = '';
        for (let sh = 0; sh <= 23; sh++) {
          const opt = document.createElement('option');
          opt.value = sh;
          opt.textContent = `${String(sh).padStart(2, '0')}:00`;
          if (sh === defaultStartVal) opt.selected = true;
          selStart.appendChild(opt);
        }
        for (let eh = 1; eh <= 24; eh++) {
          const opt = document.createElement('option');
          opt.value = eh;
          opt.textContent = `${String(eh).padStart(2, '0')}:00`;
          if (eh === defaultEndVal) opt.selected = true;
          selEnd.appendChild(opt);
        }
      }

      const selScope = document.getElementById('selHoursScope');
      if (selScope && selScope.options.length >= 2) {
        selScope.options[0].textContent = `Tik šiai konkrečiai dienai (${iso})`;
        selScope.options[1].textContent = `Visoms ${weekday} dienoms (visada)`;
      }

      // Valandų tinklelis su tiesioginiu atidarymo / uždarymo valdymu
      hourlyEl.innerHTML = '';
      if (!isDayEnabled) {
        hourlyEl.innerHTML = `
          <div style="background:rgba(245,158,11,0.1); border:1px dashed rgba(245,158,11,0.45); border-radius:8px; padding:1rem; color:#fcd34d; font-size:0.86rem; line-height:1.5;">
            <strong>📅 Šią dieną pagal savaitės grafiką nedirbame.</strong><br>
            Norėdami atidaryti bet kokias valandas (dieną ar naktį, pvz. 00:00–24:00), pasirinkite <strong>Nuo / Iki</strong> viršuje ir paspauskite <strong>„💾 Atnaujinti laiką“</strong> arba spauskite <strong>„🔓 Atidaryti visą dieną“</strong>.
          </div>
        `;
      }
      for (let h = startH; h <= endH; h++) {
        const hourStr = (h < 10 ? '0' : '') + h + ':00';
        
        let rageBooking = null;
        let axe1Booking = null;
        let axe2Booking = null;
        let allBlockBooking = null;

        activeBookings.forEach(r => {
          const act = r.activity || '';
          const l = r.lane || '';
          const sH = parseInt(r.time, 10);
          const startStr = (sH < 10 ? '0' : '') + sH + ':00';
          const nextStr = ((sH + 1) < 10 ? '0' : '') + (sH + 1) + ':00';
          const isBlk = isBlockItem(r);

          if (isBlk && act.includes('Visos')) {
            if (hourStr === startStr) allBlockBooking = r;
          } else if (act.includes('Pykčio')) {
            if (hourStr === startStr) rageBooking = r;
          } else if (act.includes('Kirvių')) {
            if (hourStr === startStr) {
              if (l.includes('2')) axe2Booking = r;
              else if (l.includes('Visi')) { axe1Booking = r; axe2Booking = r; }
              else axe1Booking = r;
            }
          } else if (act.includes('KOMBO')) {
            if (hourStr === startStr) {
              if (l.includes('2')) axe2Booking = r;
              else axe1Booking = r;
            }
            if (hourStr === nextStr) {
              rageBooking = r;
            }
          }
        });

        if (allBlockBooking) {
          if (!rageBooking) rageBooking = allBlockBooking;
          if (!axe1Booking) axe1Booking = allBlockBooking;
          if (!axe2Booking) axe2Booking = allBlockBooking;
        }

        const isRageBlocked = rageBooking && isBlockItem(rageBooking);
        const isAxe1Blocked = axe1Booking && isBlockItem(axe1Booking);
        const isAxe2Blocked = axe2Booking && isBlockItem(axe2Booking);
        const isWholeHourBlocked = isRageBlocked && (isAxe1Blocked && isAxe2Blocked || (allBlockBooking !== null));

        // Pykčio kambario langelis
        let rageHtml = '';
        if (isRageBlocked) {
          rageHtml = `
            <div class="slot-status" style="background:rgba(239,68,68,0.18); color:#fca5a5; border:1px solid rgba(239,68,68,0.4); display:flex; justify-content:space-between; align-items:center;">
              <span>💥 🔒 Nedirbame (Uždaryta)</span>
              <form method="POST" style="margin:0; display:inline;">
                <input type="hidden" name="action" value="toggle_slot_block">
                <input type="hidden" name="b_date" value="${iso}">
                <input type="hidden" name="b_time" value="${hourStr}">
                <input type="hidden" name="b_target" value="rage">
                <input type="hidden" name="b_block" value="0">
                <button type="submit" class="btn btn-success" style="font-size:0.68rem; padding:2px 6px;" title="Atidaryti pykčio kambarį šią valandą">🔓 Atidaryti</button>
              </form>
            </div>
          `;
        } else if (rageBooking) {
          rageHtml = `
            <div class="slot-status status-booked" title="Užsakovas: ${rageBooking.name} (${rageBooking.phone})">
              💥 Užimta: ${rageBooking.name.split(' ')[0]} ${rageBooking.activity.includes('KOMBO') ? '(KOMBO)' : ''}
            </div>
          `;
        } else {
          rageHtml = `
            <div class="slot-status status-free" style="display:flex; justify-content:space-between; align-items:center;">
              <span>💥 Laisva</span>
              <form method="POST" style="margin:0; display:inline;">
                <input type="hidden" name="action" value="toggle_slot_block">
                <input type="hidden" name="b_date" value="${iso}">
                <input type="hidden" name="b_time" value="${hourStr}">
                <input type="hidden" name="b_target" value="rage">
                <input type="hidden" name="b_block" value="1">
                <button type="submit" class="btn btn-danger" style="font-size:0.68rem; padding:2px 6px;" title="Uždaryti pykčio kambarį (Nedirbame)">🔒 Uždaryti</button>
              </form>
            </div>
          `;
        }

        // Kirvių takelių langelis
        let axeHtml = '';
        if (isAxe1Blocked && isAxe2Blocked) {
          axeHtml = `
            <div class="slot-status" style="background:rgba(239,68,68,0.18); color:#fca5a5; border:1px solid rgba(239,68,68,0.4); display:flex; justify-content:space-between; align-items:center;">
              <span>🪓 🔒 Nedirbame (Uždaryta)</span>
              <form method="POST" style="margin:0; display:inline;">
                <input type="hidden" name="action" value="toggle_slot_block">
                <input type="hidden" name="b_date" value="${iso}">
                <input type="hidden" name="b_time" value="${hourStr}">
                <input type="hidden" name="b_target" value="axe">
                <input type="hidden" name="b_block" value="0">
                <button type="submit" class="btn btn-success" style="font-size:0.68rem; padding:2px 6px;" title="Atidaryti kirvių takelius šią valandą">🔓 Atidaryti</button>
              </form>
            </div>
          `;
        } else {
          const axeFull = (axe1Booking && axe2Booking);
          const axeText = axeFull ? 'Užimti abu' :
            (axe1Booking ? (axe1Booking.name.split(' ')[0] + ' | T2 laisvas') :
            (axe2Booking ? ('T1 laisvas | ' + axe2Booking.name.split(' ')[0]) : '2 tak. laisvi'));
          axeHtml = `
            <div class="slot-status ${axe1Booking || axe2Booking ? 'status-booked' : 'status-free'}" style="display:flex; justify-content:space-between; align-items:center;">
              <span style="overflow:hidden; text-overflow:ellipsis;">🪓 ${axeText}</span>
              <form method="POST" style="margin:0; display:inline;">
                <input type="hidden" name="action" value="toggle_slot_block">
                <input type="hidden" name="b_date" value="${iso}">
                <input type="hidden" name="b_time" value="${hourStr}">
                <input type="hidden" name="b_target" value="axe">
                <input type="hidden" name="b_block" value="1">
                <button type="submit" class="btn btn-danger" style="font-size:0.68rem; padding:2px 6px;" title="Uždaryti kirvių takelius (Nedirbame)">🔒 Uždaryti</button>
              </form>
            </div>
          `;
        }

        // Visos valandos bendras mygtukas
        let hourBtn = '';
        if (isWholeHourBlocked) {
          hourBtn = `
            <form method="POST" style="margin:0; display:inline;">
              <input type="hidden" name="action" value="toggle_slot_block">
              <input type="hidden" name="b_date" value="${iso}">
              <input type="hidden" name="b_time" value="${hourStr}">
              <input type="hidden" name="b_target" value="all">
              <input type="hidden" name="b_block" value="0">
              <button type="submit" class="btn btn-success" style="font-size:0.75rem; padding:0.3rem 0.65rem;" title="Atidaryti visas pramogas šią valandą">
                🔓 Atidaryti
              </button>
            </form>
          `;
        } else {
          hourBtn = `
            <form method="POST" style="margin:0; display:inline;">
              <input type="hidden" name="action" value="toggle_slot_block">
              <input type="hidden" name="b_date" value="${iso}">
              <input type="hidden" name="b_time" value="${hourStr}">
              <input type="hidden" name="b_target" value="all">
              <input type="hidden" name="b_block" value="1">
              <button type="submit" class="btn btn-danger" style="font-size:0.75rem; padding:0.3rem 0.65rem;" title="Uždaryti visą šią valandą (Nedirbame)">
                🔒 Nedirbame
              </button>
            </form>
          `;
        }

        const row = document.createElement('div');
        row.className = 'hour-row';
        row.innerHTML = `
          <div class="hour-time">${hourStr}</div>
          ${rageHtml}
          ${axeHtml}
          <div>${hourBtn}</div>
        `;
        hourlyEl.appendChild(row);
      }

      // Dienos sąrašas: atskiriame klientų rezervacijas nuo uždarytų laikų
      listEl.innerHTML = '';
      if (dayBookings.length === 0) {
        listEl.innerHTML = `<div style="color:var(--muted); font-size:0.85rem; padding:1rem; text-align:center;">Šią dieną rezervacijų ar uždarytų laikų nėra. Visi laikai laisvi!</div>`;
      } else {
        let clientHtml = '';
        if (clientBookings.length === 0) {
          clientHtml = `<div style="color:var(--muted); font-size:0.85rem; padding:0.6rem; background:rgba(255,255,255,0.02); border-radius:6px; margin-bottom:0.75rem;">Klientų rezervacijų šią dieną nėra.</div>`;
        } else {
          clientBookings.forEach(r => {
            clientHtml += `
              <div class="res-card-item">
                <div class="res-card-top">
                  <div>
                    <strong style="font-size:1rem; color:#fff;">${r.name}</strong>
                    <div style="font-size:0.85rem; color:var(--accent); font-weight:700; margin-top:2px;">
                      🕒 ${r.time} val. • <code>${r.id}</code>
                    </div>
                  </div>
                  <span class="badge ${r.status === 'Įvykusi' ? 'badge-success' : (r.status === 'Atšaukta' ? 'badge-canceled' : 'badge-pending')}">
                    ${r.status}
                  </span>
                </div>
                
                <div style="font-size:0.85rem; color:var(--muted); line-height:1.6; margin-bottom:0.75rem;">
                  • <strong>Pramoga:</strong> ${r.activity} ${r.lane ? '(' + r.lane + ')' : ''} (${r.count || 1} asm., ${r.activity.includes('KOMBO') ? '2 val. sesija' : '1 val.'})<br>
                  • <strong>Kontaktai:</strong> <a href="tel:${r.phone}" style="color:#34d399; font-weight:bold; text-decoration:none;">📞 ${r.phone}</a> | ${r.email ? `<a href="mailto:${r.email}" style="color:#60a5fa; text-decoration:none;">✉️ ${r.email}</a>` : '<span style="color:#64748b; font-style:italic;">El. paštas nenurodytas</span>'}<br>
                  • <strong>Mokėtina suma:</strong> <strong style="color:var(--accent);">${r.price}</strong>
                  ${r.confirmation_sent ? `<div style="font-size:0.75rem; color:#34d399; margin-top:3px;">✉️ Patvirtinimo laiškas išsiųstas: <strong>${r.confirmation_sent}</strong></div>` : ''}
                  ${r.review_email_sent ? `<div style="font-size:0.75rem; color:#fbbf24; margin-top:2px;">⭐ Atsiliepimo kvietimas išsiųstas: <strong>${r.review_email_sent}</strong></div>` : ''}
                </div>

                <div style="display:flex; justify-content:space-between; align-items:center; border-top:1px solid var(--border); padding-top:0.6rem; flex-wrap:wrap; gap:0.4rem;">
                  <div style="display:flex; align-items:center; flex-wrap:wrap; gap:4px;">
                    <button type="button" class="btn btn-secondary" style="font-size:0.75rem; padding:0.25rem 0.6rem;" onclick='openEditModal(${JSON.stringify(r)})'>
                      ✏️ Redaguoti
                    </button>
                    <form method="POST" style="display:inline-block; margin:0;">
                      <input type="hidden" name="action" value="update_res_status">
                      <input type="hidden" name="redirect_tab" value="kalendorius">
                      <input type="hidden" name="redirect_date" value="${iso}">
                      <input type="hidden" name="res_id" value="${r.id}">
                      <select name="new_status" onchange="this.form.submit()" style="background:#090a0f; color:#fff; border:1px solid var(--border); padding:0.25rem 0.5rem; border-radius:6px; font-size:0.8rem; cursor:pointer;">
                        <option value="Gauta" ${r.status === 'Gauta' ? 'selected' : ''}>Gauta</option>
                        <option value="Patvirtinta" ${r.status === 'Patvirtinta' ? 'selected' : ''}>Patvirtinta</option>
                        <option value="Įvykusi" ${r.status === 'Įvykusi' ? 'selected' : ''}>Įvykusi</option>
                        <option value="Atšaukta" ${r.status === 'Atšaukta' ? 'selected' : ''}>Atšaukta (atlaisvina laiką)</option>
                        <option value="Uždaryta" ${r.status === 'Uždaryta' ? 'selected' : ''}>Uždaryta</option>
                      </select>
                    </form>

                    ${r.email ? `
                      <form method="POST" style="display:inline-block; margin:0;" onsubmit="return confirm('Ar išsiųsti rezervacijos patvirtinimo el. laišką klientui (' + ${JSON.stringify(r.email)} + ')?')">
                        <input type="hidden" name="action" value="send_confirmation_email">
                        <input type="hidden" name="redirect_tab" value="kalendorius">
                        <input type="hidden" name="redirect_date" value="${iso}">
                        <input type="hidden" name="res_id" value="${r.id}">
                        <button type="submit" class="btn btn-secondary" style="font-size:0.75rem; padding:0.25rem 0.55rem; background:rgba(16,185,129,0.12); border-color:rgba(16,185,129,0.35); color:#34d399;" title="${r.confirmation_sent ? 'Patvirtinimas siųstas (' + r.confirmation_sent + '). Spauskite norint pakartoti.' : 'Išsiųsti patvirtinimo el. laišką'}">
                          ✉️ ${r.confirmation_sent ? 'Patvirtinta ✓' : 'Siųsti patvirtinimą'}
                        </button>
                      </form>

                      <form method="POST" style="display:inline-block; margin:0;" onsubmit="return confirm('Ar išsiųsti padėkos ir Google atsiliepimo kvietimo el. laišką klientui (' + ${JSON.stringify(r.email)} + ')?')">
                        <input type="hidden" name="action" value="send_review_request_email">
                        <input type="hidden" name="redirect_tab" value="kalendorius">
                        <input type="hidden" name="redirect_date" value="${iso}">
                        <input type="hidden" name="res_id" value="${r.id}">
                        <button type="submit" class="btn btn-secondary" style="font-size:0.75rem; padding:0.25rem 0.55rem; background:rgba(184,20,27,0.15); border-color:rgba(184,20,27,0.4); color:#fbbf24;" title="${r.review_email_sent ? 'Atsiliepimas siųstas (' + r.review_email_sent + '). Spauskite norint pakartoti.' : 'Išsiųsti padėkos ir Google atsiliepimo kvietimą'}">
                          ⭐ ${r.review_email_sent ? 'Atsiliepimas siųstas ✓' : 'Siųsti atsiliepimą'}
                        </button>
                      </form>
                    ` : `
                      <span style="font-size:0.72rem; color:#64748b; font-style:italic;" title="Norėdami siųsti laišką, įrašykite el. paštą per Redaguoti">(Reikia el. pašto)</span>
                    `}
                  </div>

                  <form method="POST" style="display:inline-block;" onsubmit="return confirm('Ar tikrai norite visam laikui ištrinti šią rezervaciją?')">
                    <input type="hidden" name="action" value="delete_res">
                    <input type="hidden" name="redirect_tab" value="kalendorius">
                    <input type="hidden" name="redirect_date" value="${iso}">
                    <input type="hidden" name="del_id" value="${r.id}">
                    <button type="submit" style="background:none; border:none; color:#ef4444; font-size:0.85rem; cursor:pointer;" title="Ištrinti rezervaciją">🗑️ Ištrinti</button>
                  </form>
                </div>
              </div>
            `;
          });
        }

        let blocksHtml = '';
        if (blocks.length > 0) {
          blocks.forEach(r => {
            blocksHtml += `
              <div class="res-card-item" style="border-left: 3px solid #ef4444; background: rgba(239, 68, 68, 0.06); margin-bottom: 0.6rem;">
                <div class="res-card-top">
                  <div>
                    <strong style="font-size:0.95rem; color:#fca5a5;">🔒 Nedirbame (Uždarytas laikas)</strong>
                    <div style="font-size:0.85rem; color:var(--accent); font-weight:700; margin-top:2px;">
                      🕒 ${r.time} val. • <code>${r.id}</code>
                    </div>
                  </div>
                  <span class="badge badge-canceled">Nedirbame</span>
                </div>
                <div style="font-size:0.85rem; color:var(--muted); line-height:1.5; margin-bottom:0.5rem;">
                  • <strong>Pramoga:</strong> ${r.activity} ${r.lane ? '(' + r.lane + ')' : ''}<br>
                  • <strong>Pastaba:</strong> ${r.note || 'Rankiniu būdu uždarytas administratoriaus'}
                </div>
                <div style="display:flex; justify-content:flex-end; border-top:1px solid var(--border); padding-top:0.5rem;">
                  <form method="POST" style="display:inline-block; margin:0;">
                    <input type="hidden" name="action" value="delete_res">
                    <input type="hidden" name="redirect_tab" value="kalendorius">
                    <input type="hidden" name="redirect_date" value="${iso}">
                    <input type="hidden" name="del_id" value="${r.id}">
                    <button type="submit" class="btn btn-success" style="font-size:0.8rem; padding:0.3rem 0.75rem;">
                      🔓 Atidaryti laiką (Pašalinti bloką)
                    </button>
                  </form>
                </div>
              </div>
            `;
          });
        }

        listEl.innerHTML = `
          <div style="margin-bottom:0.6rem; font-weight:600; font-size:0.88rem; color:#fff;">📋 Klientų rezervacijos (${clientBookings.length}):</div>
          ${clientHtml}
          ${blocks.length > 0 ? `
            <div style="margin:1.2rem 0 0.6rem 0; font-weight:600; font-size:0.88rem; color:#fca5a5;">🔒 Uždaryti laikai / Nedirbame (${blocks.length} val.):</div>
            ${blocksHtml}
          ` : ''}
        `;
      }
    }

    // Modalinis langas: Užsakymas telefonu
    function openManualModal() {
      document.getElementById('m_iso_date').value = selectedIsoDate;
      populateManualTimes();
      document.getElementById('manualModal').style.display = 'flex';
    }
    function closeManualModal() {
      document.getElementById('manualModal').style.display = 'none';
    }

    function updateManualLaneSelect() {
      const act = document.getElementById('m_activity').value;
      const laneWrap = document.getElementById('m_lane_wrapper');
      const prcInput = document.getElementById('m_price');
      laneWrap.style.display = (act.includes('Kirvių') || act.includes('KOMBO')) ? 'block' : 'none';
      const isPromo = <?= json_encode($adminPromoActive) ?>;
      if (act.includes('KOMBO')) prcInput.value = isPromo ? '45 €' : '50 €';
      else prcInput.value = isPromo ? '25 €' : '30 €';
      populateManualTimes();
    }

    function syncDayHoursRange() {
      const selStart = document.getElementById('selHoursStart');
      const selEnd = document.getElementById('selHoursEnd');
      if (!selStart || !selEnd) return;
      const s = parseInt(selStart.value, 10);
      const e = parseInt(selEnd.value, 10);
      if (e <= s) {
        selEnd.value = String(Math.min(24, s + 1));
      }
    }

    function setFullDay24Hours() {
      const selStart = document.getElementById('selHoursStart');
      const selEnd = document.getElementById('selHoursEnd');
      if (selStart) selStart.value = '0';
      if (selEnd) selEnd.value = '24';
    }

    function populateManualTimes() {
      const timeSelect = document.getElementById('m_time');
      if (!timeSelect) return;
      timeSelect.innerHTML = '';
      const isKombo = (document.getElementById('m_activity')?.value || '').includes('KOMBO');
      const maxH = isKombo ? 22 : 23;

      for (let h = 0; h <= maxH; h++) {
        const hourStr = String(h).padStart(2, '0') + ':00';
        const hEnd = isKombo ? (h + 2) : (h + 1);
        const endStr = String(hEnd).padStart(2, '0') + ':00';
        const opt = document.createElement('option');
        opt.value = `${hourStr} - ${endStr}`;
        opt.textContent = isKombo ? `${hourStr} - ${endStr} val. (2 val.)` : `${hourStr} - ${endStr} val.`;
        if (h === 18) opt.selected = true;
        timeSelect.appendChild(opt);
      }
    }

    function populateEditTimeOptions(currentTimeStr) {
      const timeSelect = document.getElementById('e_time');
      if (!timeSelect) return;

      const act = document.getElementById('e_activity')?.value || '';
      const isKombo = act.includes('KOMBO');
      const maxH = isKombo ? 22 : 23;

      // Ištraukiame pradžios valandą iš esamo laiko (pvz. "16:00", "16:00 - 17:00", "16:00 - 18:00")
      let targetStartH = NaN;
      if (currentTimeStr) {
        const m = String(currentTimeStr).match(/(\d{1,2})/);
        if (m) targetStartH = parseInt(m[1], 10);
      }

      timeSelect.innerHTML = '';
      let matched = false;
      for (let h = 0; h <= maxH; h++) {
        const hourStr = String(h).padStart(2, '0') + ':00';
        const hEnd = isKombo ? (h + 2) : (h + 1);
        const endStr = String(hEnd).padStart(2, '0') + ':00';
        const val = `${hourStr} - ${endStr}`;
        const opt = document.createElement('option');
        opt.value = val;
        opt.textContent = isKombo ? `${hourStr} - ${endStr} val. (2 val.)` : `${hourStr} - ${endStr} val.`;
        if (!isNaN(targetStartH) && h === targetStartH) {
          opt.selected = true;
          matched = true;
        }
        timeSelect.appendChild(opt);
      }

      // Jei esamas laikas buvo nestandartinis (pvz., 23:00 KOMBO), pridedame jį, kad neprarastų
      if (!matched && currentTimeStr && String(currentTimeStr).trim() !== '') {
        const customOpt = document.createElement('option');
        customOpt.value = String(currentTimeStr).trim();
        customOpt.textContent = String(currentTimeStr).trim();
        customOpt.selected = true;
        timeSelect.prepend(customOpt);
      }
    }

    // Modalinis langas: Rezervacijos redagavimas
    function openEditModal(r) {
      document.getElementById('e_id').value = r.id || '';
      document.getElementById('e_name').value = r.name || '';
      document.getElementById('e_phone').value = r.phone || '';
      document.getElementById('e_email').value = r.email || '';
      
      const act = r.activity || '';
      const actSelect = document.getElementById('e_activity');
      if (act.includes('Pykčio')) actSelect.value = 'Pykčio kambarys';
      else if (act.includes('Kirvių')) actSelect.value = 'Kirvių mėtymas';
      else if (act.includes('KOMBO')) actSelect.value = 'KOMBO paketas';
      else actSelect.value = 'Uždarytas laikas (Visos pramogos)';

      document.getElementById('e_lane').value = r.lane || '';
      document.getElementById('e_count').value = r.count || 1;
      document.getElementById('e_date').value = r.iso_date || r.date || selectedIsoDate;
      populateEditTimeOptions(r.time || '');
      document.getElementById('e_price').value = r.price || '';
      document.getElementById('e_status').value = r.status || 'Patvirtinta';
      document.getElementById('e_redirect_date').value = selectedIsoDate;

      updateEditLaneVisibility(true);
      document.getElementById('editModal').style.display = 'flex';
    }

    function closeEditModal() {
      document.getElementById('editModal').style.display = 'none';
    }

    function updateEditLaneVisibility(skipTimeRefresh) {
      const act = document.getElementById('e_activity').value;
      const box = document.getElementById('e_lane_box');
      if (box) {
        box.style.display = (act.includes('Kirvių') || act.includes('KOMBO')) ? 'block' : 'none';
      }
      if (!skipTimeRefresh) {
        const curTime = document.getElementById('e_time')?.value || '';
        populateEditTimeOptions(curTime);
      }
    }

    // Akcijos greito laiko nustatymas
    function setPromoHours(hours) {
      const d = new Date(Date.now() + hours * 3600 * 1000);
      const pad = n => String(n).padStart(2, '0');
      const val = `${d.getFullYear()}-${pad(d.getMonth()+1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
      const input = document.getElementById('promo_end_time');
      const chk = document.getElementById('promo_enabled');
      if (input) input.value = val;
      if (chk) chk.checked = true;
    }

    function setPromoWeekend() {
      const d = new Date();
      const day = d.getDay();
      const diff = (7 - day) % 7;
      d.setDate(d.getDate() + diff);
      const pad = n => String(n).padStart(2, '0');
      const val = `${d.getFullYear()}-${pad(d.getMonth()+1)}-${pad(d.getDate())}T23:59`;
      const input = document.getElementById('promo_end_time');
      const chk = document.getElementById('promo_enabled');
      if (input) input.value = val;
      if (chk) chk.checked = true;
    }

    // Inicializacija
    if (document.getElementById('adminCalGrid')) {
      renderAdminCalendar();
      renderDaySchedule(selectedIsoDate);
    }

    // Baro naujų užsakymų atnaujinimas ir garsinis signalas
    (function initBarLiveNotifier() {
      let lastPaidCount = <?= (int)($activeBarOrdersCount ?? 0) ?>;
      let soundEnabled = true;

      window.toggleBarSound = function(enabled) {
        soundEnabled = enabled;
        try {
          localStorage.setItem('th_bar_sound', enabled ? '1' : '0');
        } catch(e) {}
      };

      try {
        const saved = localStorage.getItem('th_bar_sound');
        if (saved !== null) {
          soundEnabled = (saved === '1');
          const cb = document.getElementById('barSoundToggle');
          if (cb) cb.checked = soundEnabled;
        }
      } catch(e) {}

      function playChime() {
        if (!soundEnabled) return;
        try {
          const ctx = new (window.AudioContext || window.webkitAudioContext)();
          const osc = ctx.createOscillator();
          const gain = ctx.createGain();
          osc.type = 'sine';
          osc.frequency.setValueAtTime(587.33, ctx.currentTime);
          osc.frequency.setValueAtTime(880.00, ctx.currentTime + 0.12);
          gain.gain.setValueAtTime(0.3, ctx.currentTime);
          gain.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + 0.6);
          osc.connect(gain);
          gain.connect(ctx.destination);
          osc.start();
          osc.stop(ctx.currentTime + 0.6);
        } catch(e) {}
      }

      // Tikriname kas 10 sekundžių
      setInterval(async () => {
        try {
          const res = await fetch('admin.php?api=bar_orders_poll');
          if (!res.ok) return;
          const data = await res.json();
          if (typeof data.paid_count === 'number') {
            if (data.paid_count > lastPaidCount) {
              playChime();
              if (window.location.search.includes('tab=baras')) {
                window.location.reload();
              }
            }
            lastPaidCount = data.paid_count;
          }
        } catch(e) {}
      }, 10000);
    })();
  </script>
<?php endif; ?>

</body>
</html>
