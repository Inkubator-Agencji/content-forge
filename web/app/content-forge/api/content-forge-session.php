<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/cf-origin.php';

require_once __DIR__ . '/cf-jobs.php';
if (PHP_SAPI === 'cli') {
    $k = array_search('--job', $GLOBALS['argv'] ?? [], true);
    if ($k !== false && isset($GLOBALS['argv'][$k + 1])) cf_job_wykonaj_wspolne('cs', (string) $GLOBALS['argv'][$k + 1], 'cf_cs_generacja');
    return;
}

header('Content-Type: application/json; charset=utf-8');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Dozwolona jest tylko metoda POST.'], JSON_UNESCAPED_UNICODE);
    exit;
}

require_once dirname(__FILE__) . '/../../wp-load.php';
require_once __DIR__ . '/usage-logger.php';
cf_require_tool_access();

try {
    enforceOrigin();

    $payload = readJsonInput(30000);
    $action  = trim((string) ($payload['action'] ?? 'generate'));
    if ($action === 'status') { cf_job_status('cs', $payload, 'content_forge_session'); }
    // Limiter ZA statusem - odpytywanie co 2,5 s nie moze go zbijac (lekcja: 429 ubijalo czekanie).
    enforceRateLimit(8, 60);

    // ── SAVE SESSION (server-side history) ──
    if ($action === 'save_session') {
        $sessionData = $payload['session'] ?? null;
        if (!is_array($sessionData)) {
            throw new InvalidArgumentException('Brak danych sesji.', 400);
        }
        $sessionDate = saveSession($sessionData);
        echo json_encode(['ok' => true, 'session_date' => $sessionDate], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // ── LOAD SESSIONS HISTORY ──
    if ($action === 'load_sessions') {
        // Ensure WordPress is loaded for auth check
        require_once dirname(__DIR__) . '/../wp-load.php';
        $sessions = loadSessions();
        echo json_encode(['ok' => true, 'sessions' => $sessions], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // ── UPDATE ACCEPTED COUNT (after topics added to calendar) ──
    // Updates the most-recently saved session's accepted count.
    // JS calls this after cfsBatchAccept / cfsAcceptTopic with the session's date token.
    if ($action === 'update_session_accepted') {
        require_once dirname(__DIR__) . '/../wp-load.php';
        $uid         = get_current_user_id();
        $pid         = (int) ($_GET['pid'] ?? 0);
        $sessionDate = mb_substr(trim((string) ($payload['session_date'] ?? '')), 0, 25);
        $addedCount  = (int) ($payload['added'] ?? 0);
        if ($uid > 0 && $addedCount > 0) {
            $dbCfg = require dirname(__DIR__) . '/../db-config.php';
            $pdo = new PDO(
                'mysql:host=' . $dbCfg['host'] . ';dbname=' . $dbCfg['dbname'] . ';charset=' . $dbCfg['charset'],
                $dbCfg['user'], $dbCfg['password'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
            $stmt = $pdo->prepare('SELECT id, data FROM user_tool_data WHERE wp_user_id = ? AND profile_id = ? AND tool_key = ? LIMIT 1');
            $stmt->execute([$uid, $pid, 'forge_sessions']);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $sessions = json_decode($row['data'], true) ?: [];
                $updated = false;
                // Find by date token if provided, otherwise update sessions[0] (most recent)
                foreach ($sessions as &$s) {
                    if ($sessionDate !== '' && isset($s['date']) && substr($s['date'], 0, 16) === substr($sessionDate, 0, 16)) {
                        $s['accepted'] = (int)($s['accepted'] ?? 0) + $addedCount;
                        $updated = true;
                        break;
                    }
                }
                unset($s);
                if (!$updated && !empty($sessions)) {
                    $sessions[0]['accepted'] = (int)($sessions[0]['accepted'] ?? 0) + $addedCount;
                }
                $upd = $pdo->prepare('UPDATE user_tool_data SET data = ?, updated_at = NOW() WHERE id = ?');
                $upd->execute([json_encode($sessions, JSON_UNESCAPED_UNICODE), $row['id']]);
            }
        }
        echo json_encode(['ok' => true], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // ── CLEAR SESSIONS HISTORY ──
    if ($action === 'clear_sessions') {
        require_once dirname(__DIR__) . '/../wp-load.php';
        $uid = get_current_user_id();
        $pid = (int) ($_GET['pid'] ?? 0);
        if ($uid > 0) {
            $dbCfg = require dirname(__DIR__) . '/../db-config.php';
            $pdo = new PDO(
                'mysql:host=' . $dbCfg['host'] . ';dbname=' . $dbCfg['dbname'] . ';charset=' . $dbCfg['charset'],
                $dbCfg['user'], $dbCfg['password'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
            $stmt = $pdo->prepare("DELETE FROM user_tool_data WHERE wp_user_id = ? AND profile_id = ? AND tool_key = 'forge_sessions'");
            $stmt->execute([$uid, $pid]);
        }
        echo json_encode(['ok' => true], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // ── REGENERATE SINGLE TOPIC ──
    if ($action === 'regenerate_topic') {
        // Load WordPress/Bible FIRST to avoid global variable overwrites
        $bibliaContext  = loadBibliaProfile();
        $voiceDnaContext = loadVoiceDna();
        $config         = loadGeminiConfig();
        $systemPrompt   = loadSystemPrompt();

        // Extract payload AFTER wp-load
        $rejectedTopic = mb_substr(trim((string) ($payload['rejectedTitle'] ?? '')), 0, 500);
        $cfCategory    = mb_substr(trim((string) ($payload['category']      ?? '')), 0, 50);
        $cfPillar      = mb_substr(trim((string) ($payload['pillar']        ?? '')), 0, 100);

        if ($rejectedTopic === '') {
            throw new InvalidArgumentException('Brak tematu do zastąpienia.', 400);
        }

        $userPrompt = buildRegeneratePrompt($rejectedTopic, $cfCategory, $cfPillar, $bibliaContext, $voiceDnaContext);
        $rawText    = callGemini($config['api_key'], $config['model'], $systemPrompt, $userPrompt);
        $topic      = parseTopicJson($rawText);

        echo json_encode(['ok' => true, 'topic' => $topic], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    // ── GENERATE MODE - main session ──
    // IMPORTANT: Load WordPress/Bible FIRST - wp-load.php overwrites global $month, $year etc.
    $bibliaContext  = loadBibliaProfile();
    $voiceDnaContext = loadVoiceDna();
    $config         = loadGeminiConfig();
    $systemPrompt   = loadSystemPrompt();

    // Extract payload AFTER wp-load to avoid WordPress overwriting our variables
    $cfMonth   = mb_substr(trim((string) ($payload['month']     ?? '')), 0, 30);
    $cfMode    = trim((string) ($payload['mode']      ?? 'maintenance'));
    $cfStrat   = mb_substr(trim((string) ($payload['strategy']  ?? 'standard')), 0, 30);
    $cfCount   = max(4, min(31, (int) ($payload['count'] ?? 15)));
    $cfPillars = is_array($payload['pillars'] ?? null) ? $payload['pillars'] : [];
    $cfGoal    = mb_substr(trim((string) ($payload['goal']      ?? '')), 0, 300);
    $cfFocus   = mb_substr(trim((string) ($payload['focus']     ?? '')), 0, 200);
    $cfSources = is_array($payload['sources'] ?? null) ? $payload['sources'] : [];
    $cfEeiMix  = is_array($payload['eeiMix'] ?? null) ? $payload['eeiMix'] : ['edu' => 40, 'emo' => 30, 'ins' => 30];
    $cfPolar   = max(0, min(2, (int) ($payload['polarMin'] ?? 0)));
    $cfContext  = mb_substr(trim((string) ($payload['context']   ?? '')), 0, 500);

    if (empty($cfPillars)) {
        throw new InvalidArgumentException('Wybierz co najmniej jeden filar.', 400);
    }

    // Load previous session titles for anti-repeat
    $previousTitles = loadPreviousSessionTitles();

    $userPrompt = buildUserPrompt(
        $cfMonth, $cfMode, $cfStrat, $cfCount, $cfPillars, $cfGoal, $cfFocus,
        $cfSources, $cfEeiMix, $cfPolar, $cfContext,
        $bibliaContext, $voiceDnaContext, $previousTitles
    );

    $job = ['system' => $systemPrompt, 'user' => $userPrompt,
        'context' => ['biblia' => $bibliaContext !== '', 'voiceDna' => $voiceDnaContext !== '']];
    if (cf_job_mozliwy()) cf_job_start('cs', $job, __FILE__);
    echo json_encode(cf_cs_generacja($job), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

} catch (Throwable $e) {
    $status = (int) $e->getCode();
    if ($status < 400 || $status > 599) $status = 500;
    logError($e);
    http_response_code($status);
    $msg = $status >= 500 ? 'Nie udało się wygenerować. Spróbuj ponownie.' : $e->getMessage();
    echo json_encode(['ok' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE);
}

// ─────────────────────────────────────────────────────────
// User prompt builder
// ─────────────────────────────────────────────────────────

function buildUserPrompt(
    string $month, string $mode, string $strategy, int $count, array $pillars,
    string $goal, string $focus,
    array $sources, array $eeiMix, int $polarMin, string $context,
    string $bibliaContext, string $voiceDnaContext, array $previousTitles = []
): string {
    $parts = [];

    if ($bibliaContext)  $parts[] = $bibliaContext;
    if ($voiceDnaContext) $parts[] = $voiceDnaContext;

    // Anti-repeat: previous session titles
    if (!empty($previousTitles)) {
        $parts[] = "═══ NIE POWTARZAJ TYCH TEMATÓW (z poprzednich sesji) ═══";
        foreach (array_slice($previousTitles, 0, 30) as $pt) {
            $parts[] = "- " . mb_substr($pt, 0, 80);
        }
        $parts[] = "→ Każdy nowy temat MUSI być inny niż powyższe. Nie parafrazuj - generuj świeże kąty.";
        $parts[] = "═══════════════════════════════════════════════════════";
    }

    $strategyDescriptions = [
        'starter'  => 'Starter (2/tydz.) - kursant buduje obecność, ma mało czasu. Priorytet: jakość > ilość.',
        'standard' => 'Standard (3/tydz.) - stabilny wzrost, balans jakość/ilość.',
        'growth'   => 'Growth (4/tydz.) - aktywny wzrost, budowanie autorytetu.',
        'sprint30' => 'Sprint 30-dniowy (5/tydz.) - intensywny push, launch lub szybki wzrost.',
        'sprint90' => 'Sprint 90-dniowy (7/tydz.) - maksymalna dominacja niszy.',
        'custom'   => 'Custom - kursant sam wybrał liczbę postów.',
    ];

    $parts[] = "═══ PARAMETRY CONTENT FORGE SESSION ═══";
    $parts[] = "MIESIĄC: {$month}";
    $parts[] = "STRATEGIA: " . ($strategyDescriptions[$strategy] ?? $strategyDescriptions['standard']);
    $parts[] = "TRYB: " . ($mode === 'sprint' ? 'Sprint Mode' : 'Maintenance Mode');
    $parts[] = "LICZBA TEMATÓW DO WYGENEROWANIA: {$count}";

    // Goal - the most important context for topic generation
    if ($goal) {
        $parts[] = "\n═══ CEL KURSANTA (nadrzędny kontekst - KAŻDY temat musi służyć temu celowi) ═══";
        $parts[] = $goal;
        $parts[] = "→ Dobierz TYPY postów (edukacyjny, case study, storytelling, hot take, oferta) tak aby OPTYMALNIE służyły temu celowi.";
        $parts[] = "→ Jeśli cel = wzrost followersów → więcej storytellingu, viralowych hooków, emocjonalnych tematów.";
        $parts[] = "→ Jeśli cel = sprzedaż/monetyzacja → więcej case studies, dowodów społecznych, postów z CTA do oferty.";
        $parts[] = "→ Jeśli cel = budowanie autorytetu → więcej edukacji, frameworków, kontrowersyjnych hot takes.";
        $parts[] = "→ Jeśli cel = launch produktu → więcej cross/oferta, backstage z przygotowań, countdown content.";
        $parts[] = "═══════════════════════════════════════════════════════";
    }

    // Sanitize pillars
    $cleanPillars = [];
    foreach (array_slice($pillars, 0, 7) as $p) {
        $cleanPillars[] = mb_substr(trim((string) $p), 0, 100);
    }
    $parts[] = "PRIORYTETOWE FILARY: " . implode(', ', array_filter($cleanPillars));

    // Calculate per-pillar distribution using Bible percentages
    $pillarDistribution = loadPillarPercentages($cleanPillars);
    if (!empty($pillarDistribution)) {
        $parts[] = "\n═══ ROZKŁAD TEMATÓW WG FILARÓW (z Biblii - RESPEKTUJ proporcje) ═══";
        foreach ($pillarDistribution as $name => $info) {
            $topicCount = max(1, (int) round($count * $info['pct'] / 100));
            $parts[] = "- {$name}: {$info['pct']}% → ~{$topicCount} tematów";
        }
        $parts[] = "→ Te proporcje odzwierciedlają strategię marki kursanta. Filar z 40% jest WAŻNIEJSZY niż filar z 10%.";
        $parts[] = "→ NIE rozdzielaj tematów równo - respektuj procenty!";
        $parts[] = "═══════════════════════════════════════════════════════";
    } else {
        $pillarCount = count(array_filter($cleanPillars));
        if ($pillarCount > 0) {
            $postsPerPillar = round($count / $pillarCount, 1);
            $parts[] = "ROZKŁAD: ~{$postsPerPillar} postów na filar ({$pillarCount} filarów × {$count} postów) - równomiernie bo brak procentów w Biblii";
        }
    }

    if ($focus) {
        $parts[] = "TEMAT PRZEWODNI MIESIĄCA: {$focus}";
        $parts[] = "→ 30-40% tematów powiązanych z tym tematem, reszta standardowy miks.";
    }

    if (!empty($sources)) {
        $filtered = normalizeSources($sources);
        if ($filtered) {
            $parts[] = "PREFEROWANE ŹRÓDŁA TEMATÓW: " . implode(', ', $filtered);
            $parts[] = "→ Priorytetyzuj te źródła w generacji.";
        }
    }

    // E-E-I Mix removed from topic generation - applies to post content (Post Builder), not topic selection

    if ($polarMin > 0) {
        $parts[] = "MINIMALNY POLARIZING POWER: {$polarMin}/2";
        if ($polarMin === 2) {
            $parts[] = "→ Każdy temat MUSI komuś nie spodobać się - Brutal Truth mode.";
        }
    }

    if ($context) {
        $parts[] = "DODATKOWY KONTEKST OD KURSANTA: {$context}";
        $parts[] = "→ Uwzględnij w generacji (case studies, aktualne wydarzenia, nowe oferty).";
    }

    // Strategic mix targets
    $mixTargets = calculateMixTargets($count);
    $parts[] = "\n═══ STRATEGIC CONTENT MIX TARGETS ═══";
    $parts[] = "Edukacyjny: {$mixTargets['edu']} | Case Study: {$mixTargets['case']} | Backstage: {$mixTargets['back']} | Hot Take: {$mixTargets['hot']} | Cross: {$mixTargets['cross']}";

    $parts[] = "\n═══ ZADANIE ═══";
    $parts[] = "Wygeneruj dokładnie {$count} tematów postów dla powyższych parametrów.";
    $parts[] = "Każdy temat z pełną analizą TQS (6 kryteriów, max 12 pkt).";
    $parts[] = "Tematy <8/12 oznacz jako rejected i dodaj zamiennik w polu replacement.";
    $parts[] = "Tematy 6-7 oznacz jako improve.";
    $parts[] = "Zwróć WYŁĄCZNIE poprawny JSON - bez tekstu, bez markdown code blocks.";

    return implode("\n", $parts);
}

/**
 * Front wysyła polskie nazwy źródeł, a prompt systemowy zna nazwy wewnętrzne.
 * Mapuje obie wersje na nazwy z promptu; nieznane wartości odrzuca, duplikaty usuwa.
 */
function normalizeSources(array $sources): array
{
    $map = [
        'filary contentu' => 'Filary contentu',
        'pytania avatara' => 'Pytania avatara',
        'pytania odbiorcy' => 'Pytania avatara',
        'certainty statements' => 'Certainty Statements',
        'zdania, których jesteś pewna' => 'Certainty Statements',
        'zdania, których jesteś pewien' => 'Certainty Statements',
        'twoje pewniki' => 'Certainty Statements',
        'pain points' => 'Pain Points',
        'bóle odbiorcy' => 'Pain Points',
        'content forge ai' => 'Content Forge AI',
        "competitor's failure" => "Competitor's Failure",
        'słabość konkurencji' => "Competitor's Failure",
    ];
    $out = [];
    foreach ($sources as $s) {
        if (!is_string($s)) {
            continue;
        }
        $key = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $s)));
        if (isset($map[$key])) {
            $out[$map[$key]] = true;
        }
    }
    return array_keys($out);
}

function calculateMixTargets(int $count): array
{
    // Base ratio: 5E + 3CS + 2B + 1HT + 1C = 12
    $ratio = ['edu' => 5, 'case' => 3, 'back' => 2, 'hot' => 1, 'cross' => 1];
    $ratioTotal = array_sum($ratio); // 12

    // Step 1: Float targets
    $floats = [];
    foreach ($ratio as $key => $base) {
        $floats[$key] = $count * $base / $ratioTotal;
    }

    // Step 2: Floor all
    $result = [];
    foreach ($floats as $key => $f) {
        $result[$key] = (int) floor($f);
    }

    // Step 3: Distribute remaining by highest fractional part
    $remaining = $count - array_sum($result);
    if ($remaining > 0) {
        $fractions = [];
        foreach ($floats as $key => $f) {
            $fractions[$key] = $f - floor($f);
        }
        arsort($fractions);
        foreach ($fractions as $key => $frac) {
            if ($remaining <= 0) break;
            $result[$key]++;
            $remaining--;
        }
    }

    // Step 4: Ensure every category has at least 1 when count >= 5
    if ($count >= 5) {
        foreach ($result as $key => $val) {
            if ($val === 0) {
                $maxKey = array_keys($result, max($result))[0];
                if ($result[$maxKey] > 1) {
                    $result[$maxKey]--;
                    $result[$key] = 1;
                }
            }
        }
    }

    return $result;
}

function buildRegeneratePrompt(
    string $rejectedTitle, string $category, string $pillar,
    string $bibliaContext, string $voiceDnaContext
): string {
    $parts = [];
    if ($bibliaContext)  $parts[] = $bibliaContext;
    if ($voiceDnaContext) $parts[] = $voiceDnaContext;

    $parts[] = "═══ ZADANIE: ZAPROPONUJ LEPSZY TEMAT ═══";
    $parts[] = "Odrzucony temat: \"{$rejectedTitle}\"";
    if ($category) $parts[] = "Kategoria: {$category}";
    if ($pillar)   $parts[] = "Filar: {$pillar}";
    $parts[] = "";
    $parts[] = "Wygeneruj 1 temat który jest LEPSZY od odrzuconego.";
    $parts[] = "TQS musi wynosić minimum 9/12.";
    $parts[] = "Temat musi być specyficzny, z historią/liczbami/Brutalną Prawdą.";
    $parts[] = "";
    $parts[] = "Zwróć WYŁĄCZNIE JSON jednego tematu (ta sama struktura co w pełnej sesji, bez pola replacement):";
    $parts[] = '{"id":1,"title":"...","idea":"...","category":"...","format":"...","pillar":"...","source":"...","tqs":{"specificity":0,"hookPotential":0,"sharability":0,"bibleAlignment":0,"conversionBridge":0,"polarizingPower":0,"total":0},"status":"accepted","comment":"...","replacement":null}';

    return implode("\n", $parts);
}

// ─────────────────────────────────────────────────────────
// JSON parsers
// ─────────────────────────────────────────────────────────

function parseSessionJson(string $raw): array
{
    $clean = preg_replace('/^```(?:json)?\s*/i', '', trim($raw));
    $clean = preg_replace('/\s*```$/', '', (string) $clean);
    $clean = trim((string) $clean);

    $decoded = json_decode($clean, true);
    if (!is_array($decoded)) {
        if (preg_match('/\{[\s\S]*\}/u', $clean, $m)) {
            $decoded = json_decode($m[0], true);
        }
    }

    if (!is_array($decoded) || !isset($decoded['topics']) || !is_array($decoded['topics'])) {
        logRawResponse($raw . "\n[SESSION_JSON_ERROR: " . json_last_error_msg() . "]");
        throw new RuntimeException('AI zwróciło nieprawidłowy format sesji. Spróbuj ponownie.', 502);
    }

    $topics = [];
    foreach ($decoded['topics'] as $t) {
        if (!is_array($t)) continue;
        $topic = sanitizeTopic($t);
        $topics[] = $topic;
    }

    if (empty($topics)) {
        throw new RuntimeException('AI nie zwróciło żadnych tematów. Spróbuj ponownie.', 502);
    }

    // Recalculate stats
    $totalTqs = 0;
    $catCount = ['educational' => 0, 'caseStudy' => 0, 'backstage' => 0, 'hotTake' => 0, 'cross' => 0];
    $fmtCount = ['rolka' => 0, 'karuzela' => 0, 'post' => 0, 'stories' => 0, 'live' => 0];

    foreach ($topics as $t) {
        $totalTqs += $t['tqs']['total'];
        $cat = strtolower($t['category']);
        if (preg_match('/\b(edukac|educational|eduk)\w*/', $cat)) $catCount['educational']++;
        elseif (preg_match('/\b(case\s*stud|dowód|dowod|social\s*proof)\b/', $cat)) $catCount['caseStudy']++;
        elseif (preg_match('/\b(backstage|kulisy|personal|osobist)\w*/', $cat)) $catCount['backstage']++;
        elseif (preg_match('/\b(hot\s*take|kontrowersj|polaryz)\w*/', $cat)) $catCount['hotTake']++;
        elseif (preg_match('/\b(cross|oferta|sprzeda|promo)\w*/', $cat)) $catCount['cross']++;

        $fmt = strtolower($t['format']);
        if (preg_match('/\b(rolka|reel|tiktok)\b/', $fmt)) $fmtCount['rolka']++;
        elseif (preg_match('/\b(karuzela|carousel)\b/', $fmt)) $fmtCount['karuzela']++;
        elseif (preg_match('/\b(stories|story|relacja|relacje|insta\s*story)\b/', $fmt)) $fmtCount['stories']++;
        elseif (preg_match('/\b(live|transmisja|transmisje)\b/', $fmt)) $fmtCount['live']++;
        else $fmtCount['post']++;
    }

    $count = count($topics);
    $mixTargets = calculateMixTargets($count);

    return [
        'topics'      => $topics,
        'mixCheck'    => [
            'educational' => ['target' => $mixTargets['edu'],   'actual' => $catCount['educational']],
            'caseStudy'   => ['target' => $mixTargets['case'],  'actual' => $catCount['caseStudy']],
            'backstage'   => ['target' => $mixTargets['back'],  'actual' => $catCount['backstage']],
            'hotTake'     => ['target' => $mixTargets['hot'],   'actual' => $catCount['hotTake']],
            'cross'       => ['target' => $mixTargets['cross'], 'actual' => $catCount['cross']],
        ],
        'formatCheck' => $fmtCount,
        'avgTqs'      => $count > 0 ? round($totalTqs / $count, 1) : 0,
        'summary'     => bezDlugichMyslnikow((string) ($decoded['summary'] ?? '')),
    ];
}

function parseTopicJson(string $raw): array
{
    $clean = preg_replace('/^```(?:json)?\s*/i', '', trim($raw));
    $clean = preg_replace('/\s*```$/', '', (string) $clean);
    $clean = trim((string) $clean);

    $decoded = json_decode($clean, true);
    if (!is_array($decoded)) {
        if (preg_match('/\{[\s\S]*\}/u', $clean, $m)) {
            $decoded = json_decode($m[0], true);
        }
    }

    if (!is_array($decoded)) {
        logRawResponse($raw . "\n[TOPIC_JSON_ERROR: " . json_last_error_msg() . "]");
        throw new RuntimeException('AI zwróciło nieprawidłowy format tematu. Spróbuj ponownie.', 502);
    }

    // AI sometimes returns session format {"topics":[{...}], "mixCheck":{}, ...}
    // instead of a bare topic object - extract first topic if present
    if (!isset($decoded['title']) && isset($decoded['topics']) && is_array($decoded['topics']) && !empty($decoded['topics'])) {
        $decoded = $decoded['topics'][0];
    }

    if (!is_array($decoded) || !isset($decoded['title'])) {
        logRawResponse($raw . "\n[TOPIC_JSON_ERROR: " . json_last_error_msg() . "]");
        throw new RuntimeException('AI zwróciło nieprawidłowy format tematu. Spróbuj ponownie.', 502);
    }

    return sanitizeTopic($decoded);
}

/**
 * Teksty dla kursantów mają tylko krótki myślnik "-". Model czasem wstawia
 * pauzę lub półpauzę, którą kursant kopiuje dalej do postów.
 */
function bezDlugichMyslnikow(string $s): string
{
    $s = preg_replace('/\s*[\x{2014}\x{2013}]\s*/u', ' - ', $s);
    return trim(preg_replace('/(\d) - (\d)/u', '$1-$2', (string) $s));
}

function sanitizeTopic(array $t): array
{
    $tqs = is_array($t['tqs'] ?? null) ? $t['tqs'] : [];
    $spec  = max(0, min(2, (int) ($tqs['specificity']      ?? 0)));
    $hook  = max(0, min(2, (int) ($tqs['hookPotential']    ?? 0)));
    $shar  = max(0, min(2, (int) ($tqs['sharability']      ?? 0)));
    $bible = max(0, min(2, (int) ($tqs['bibleAlignment']   ?? 0)));
    $conv  = max(0, min(2, (int) ($tqs['conversionBridge'] ?? 0)));
    $polar = max(0, min(2, (int) ($tqs['polarizingPower']  ?? 0)));
    $total = $spec + $hook + $shar + $bible + $conv + $polar;

    if ($total < 6)       $status = 'rejected';
    elseif ($total < 8)   $status = 'improve';
    elseif ($total < 11)  $status = 'accepted';
    else                  $status = 'excellent';

    $replacement = null;
    if ($status === 'rejected' && is_array($t['replacement'] ?? null) && !empty($t['replacement']['title'])) {
        $replacement = sanitizeTopic($t['replacement']);
    }

    return [
        'id'          => (int) ($t['id'] ?? 0),
        'title'       => mb_substr(bezDlugichMyslnikow((string) ($t['title'] ?? '')), 0, 500),
        'idea'        => mb_substr(bezDlugichMyslnikow((string) ($t['idea']  ?? '')), 0, 500),
        'category'    => mb_substr((string) ($t['category'] ?? 'Edukacyjny'), 0, 50),
        'format'      => mb_substr((string) ($t['format']   ?? 'Post tekstowy'), 0, 50),
        'pillar'      => mb_substr(bezDlugichMyslnikow((string) ($t['pillar']   ?? '')), 0, 100),
        'source'      => mb_substr((string) ($t['source']   ?? 'AI'), 0, 50),
        'tqs'         => [
            'specificity'      => $spec,
            'hookPotential'    => $hook,
            'sharability'      => $shar,
            'bibleAlignment'   => $bible,
            'conversionBridge' => $conv,
            'polarizingPower'  => $polar,
            'total'            => $total,
        ],
        'status'      => $status,
        'comment'     => mb_substr(bezDlugichMyslnikow((string) ($t['comment'] ?? '')), 0, 500),
        'replacement' => $replacement,
    ];
}

// ─────────────────────────────────────────────────────────
// Session history (server-side)
// ─────────────────────────────────────────────────────────

function saveSession(array $sessionData): string
{
    require_once dirname(__DIR__) . '/../wp-load.php';
    if (!is_user_logged_in()) {
        throw new RuntimeException('Musisz być zalogowany.', 401);
    }

    $uid = get_current_user_id();
    $pid = isset($_GET['pid']) ? max(0, (int) $_GET['pid']) : 0;

    $dbCfg = require dirname(__DIR__) . '/../db-config.php';
    $pdo   = new PDO(
        'mysql:host=' . $dbCfg['host'] . ';dbname=' . $dbCfg['dbname'] . ';charset=' . $dbCfg['charset'],
        $dbCfg['user'], $dbCfg['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );

    // Load existing sessions
    $stmt = $pdo->prepare('SELECT data FROM user_tool_data WHERE wp_user_id = ? AND profile_id = ? AND tool_key = ?');
    $stmt->execute([$uid, $pid, 'forge_sessions']);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    $sessions = [];
    if ($row) {
        $sessions = json_decode($row['data'], true) ?: [];
    }

    // Add new session at the beginning, keep max 20
    $sessionDate = date('Y-m-d H:i:s');
    array_unshift($sessions, [
        'date'      => $sessionDate,
        'month'     => mb_substr((string) ($sessionData['month'] ?? ''), 0, 30),
        'mode'      => mb_substr((string) ($sessionData['mode'] ?? 'maintenance'), 0, 20),
        'accepted'  => (int) ($sessionData['accepted'] ?? 0),
        'avgTqs'    => (float) ($sessionData['avgTqs'] ?? 0),
        'topTopics' => array_slice(is_array($sessionData['topTopics'] ?? null) ? $sessionData['topTopics'] : [], 0, 3),
        'topics'    => array_slice(is_array($sessionData['topics'] ?? null) ? $sessionData['topics'] : [], 0, 30),
    ]);
    $sessions = array_slice($sessions, 0, 20);

    $jsonData = json_encode($sessions, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    if ($row) {
        $stmt = $pdo->prepare('UPDATE user_tool_data SET data = ?, updated_at = NOW() WHERE wp_user_id = ? AND profile_id = ? AND tool_key = ?');
        $stmt->execute([$jsonData, $uid, $pid, 'forge_sessions']);
    } else {
        $stmt = $pdo->prepare('INSERT INTO user_tool_data (wp_user_id, profile_id, tool_key, data, created_at, updated_at) VALUES (?, ?, ?, ?, NOW(), NOW())');
        $stmt->execute([$uid, $pid, 'forge_sessions', $jsonData]);
    }
    return $sessionDate;
}

function loadSessions(): array
{
    try {
        require_once dirname(__DIR__) . '/../wp-load.php';
        if (!is_user_logged_in()) return [];

        $uid = get_current_user_id();
        $pid = isset($_GET['pid']) ? max(0, (int) $_GET['pid']) : 0;

        $dbCfg = require dirname(__DIR__) . '/../db-config.php';
        $pdo   = new PDO(
            'mysql:host=' . $dbCfg['host'] . ';dbname=' . $dbCfg['dbname'] . ';charset=' . $dbCfg['charset'],
            $dbCfg['user'], $dbCfg['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );

        $stmt = $pdo->prepare('SELECT data FROM user_tool_data WHERE wp_user_id = ? AND profile_id = ? AND tool_key = ?');
        $stmt->execute([$uid, $pid, 'forge_sessions']);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) return [];

        return json_decode($row['data'], true) ?: [];
    } catch (Throwable $e) {
        return [];
    }
}

// ─────────────────────────────────────────────────────────
// Pillar percentages from Bible
// ─────────────────────────────────────────────────────────

function loadPillarPercentages(array $selectedPillars): array
{
    try {
        if (!function_exists('is_user_logged_in') || !is_user_logged_in()) return [];

        $uid = get_current_user_id();
        $pid = isset($_GET['pid']) ? max(0, (int) $_GET['pid']) : 0;

        $dbCfg = require dirname(__DIR__) . '/../db-config.php';
        $pdo   = new PDO(
            'mysql:host=' . $dbCfg['host'] . ';dbname=' . $dbCfg['dbname'] . ';charset=' . $dbCfg['charset'],
            $dbCfg['user'], $dbCfg['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );

        $stmt = $pdo->prepare('SELECT data FROM user_tool_data WHERE wp_user_id = ? AND profile_id = ? AND tool_key = ?');
        $stmt->execute([$uid, $pid, 'biblia']);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) return [];

        $raw = json_decode($row['data'], true) ?: [];
        $result = [];
        $selectedLower = array_map('mb_strtolower', array_filter($selectedPillars));

        for ($i = 1; $i <= 7; $i++) {
            $nazwa = trim($raw["s3_f{$i}_nazwa"] ?? '');
            if ($nazwa === '') continue;

            $pct = (int) ($raw["s3_f{$i}_pct"] ?? 0);
            if ($pct <= 0) continue;

            // Only include pillars that were selected in the form
            $nazwaLower = mb_strtolower($nazwa);
            $matched = false;
            foreach ($selectedLower as $sel) {
                if ($sel === $nazwaLower || mb_strpos($nazwaLower, $sel) !== false || mb_strpos($sel, $nazwaLower) !== false) {
                    $matched = true;
                    break;
                }
            }
            if (!$matched) continue;

            $result[$nazwa] = ['pct' => $pct];
        }

        // Normalize to 100% if selected subset doesn't sum to 100
        $totalPct = array_sum(array_column($result, 'pct'));
        if ($totalPct > 0 && $totalPct !== 100) {
            foreach ($result as $name => &$info) {
                $info['pct'] = (int) round($info['pct'] * 100 / $totalPct);
            }
            unset($info);
        }

        return $result;
    } catch (Throwable $e) {
        return [];
    }
}

// ─────────────────────────────────────────────────────────
// Previous session titles (anti-repeat)
// ─────────────────────────────────────────────────────────

function loadPreviousSessionTitles(): array
{
    try {
        if (!function_exists('is_user_logged_in') || !is_user_logged_in()) return [];

        $uid = get_current_user_id();
        $pid = isset($_GET['pid']) ? max(0, (int) $_GET['pid']) : 0;

        $dbCfg = require dirname(__DIR__) . '/../db-config.php';
        $pdo   = new PDO(
            'mysql:host=' . $dbCfg['host'] . ';dbname=' . $dbCfg['dbname'] . ';charset=' . $dbCfg['charset'],
            $dbCfg['user'], $dbCfg['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );

        $stmt = $pdo->prepare('SELECT data FROM user_tool_data WHERE wp_user_id = ? AND profile_id = ? AND tool_key = ?');
        $stmt->execute([$uid, $pid, 'forge_sessions']);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) return [];

        $sessions = json_decode($row['data'], true) ?: [];
        $titles = [];

        // Collect titles from last 3 sessions
        foreach (array_slice($sessions, 0, 3) as $session) {
            $topics = $session['topics'] ?? [];
            foreach ($topics as $t) {
                $title = $t['title'] ?? $t['topic'] ?? '';
                if ($title !== '') {
                    $titles[] = $title;
                }
            }
        }

        return $titles;
    } catch (Throwable $e) {
        return [];
    }
}

// ─────────────────────────────────────────────────────────
// Gemini call
// ─────────────────────────────────────────────────────────

function callGemini(string $apiKey, string $model, string $systemPrompt, string $userPrompt): string
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('Brak rozszerzenia cURL.', 500);
    }

    $url = sprintf(
        'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent?key=%s',
        rawurlencode($model),
        rawurlencode($apiKey)
    );

    // Gemini 2.5 Pro - optimal settings for max quality content generation:
    // - temperature 0.9: high creativity while maintaining coherence for topic generation
    //   (1.0+ can cause JSON formatting issues; 0.9 = best balance of creative topics + valid JSON)
    // - topP 0.95: allows diverse vocabulary and unexpected angles (Reject Generic philosophy)
    // - topK 64: broad token sampling for creative topic ideation
    // - maxOutputTokens 65536: full capacity for 15-28 topics with complete TQS analysis
    //   (each topic ~300-500 tokens with scoring, 28 topics + summary = ~15K tokens typical)
    // - responseMimeType: application/json for guaranteed valid JSON output
    $payload = [
        'systemInstruction' => [
            'role'  => 'system',
            'parts' => [['text' => $systemPrompt]],
        ],
        'contents' => [
            ['role' => 'user', 'parts' => [['text' => $userPrompt]]],
        ],
        'generationConfig' => [
            'temperature'      => 0.9,
            'topP'             => 0.95,
            'topK'             => 64,
            'maxOutputTokens'  => 65536,
            'responseMimeType' => 'application/json',
        ],
    ];

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        CURLOPT_TIMEOUT        => 180,  // 3 minutes - large JSON generation needs more time
    ]);

    $resp   = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err    = curl_error($ch);
    curl_close($ch);

    if ($resp === false || $err !== '') {
        logError(new RuntimeException("Gemini cURL error: {$err}"));
        throw new RuntimeException('Błąd połączenia z serwerem AI. Sprawdź internet i spróbuj ponownie.', 502);
    }
    if ($status < 200 || $status >= 300) {
        // Log raw Gemini error server-side (may contain sensitive API details)
        $decoded = json_decode((string) $resp, true);
        $rawErrMsg = $decoded['error']['message'] ?? "HTTP {$status}";
        logError(new RuntimeException("Gemini API [{$status}]: {$rawErrMsg}"));

        // Return sanitized user-friendly message
        $userMessages = [
            400 => 'Nieprawidłowe zapytanie do AI. Spróbuj zmienić parametry sesji.',
            401 => 'Problem z autoryzacją API. Skontaktuj się z supportem.',
            403 => 'Dostęp do API zablokowany. Skontaktuj się z supportem.',
            429 => 'AI jest przeciążone - zbyt wiele zapytań. Poczekaj 1-2 minuty i spróbuj ponownie.',
            500 => 'Wewnętrzny błąd AI. Spróbuj ponownie za chwilę.',
            503 => 'AI jest tymczasowo niedostępne. Spróbuj ponownie za 2-3 minuty.',
        ];
        $userMsg = $userMessages[$status] ?? 'Błąd komunikacji z AI (kod ' . $status . '). Spróbuj ponownie.';
        throw new RuntimeException($userMsg, 502);
    }

    $decoded = json_decode((string) $resp, true);

    if (!is_array($decoded) || empty($decoded['candidates'][0])) {
        logRawResponse("Invalid Gemini response structure:\n" . mb_substr((string) $resp, 0, 5000));
        throw new RuntimeException('AI zwróciło nieprawidłową odpowiedź. Spróbuj ponownie.', 502);
    }

    // Check finish reason - detect truncated output
    $finishReason = $decoded['candidates'][0]['finishReason'] ?? 'UNKNOWN';
    $usageTokens  = $decoded['usageMetadata']['candidatesTokenCount'] ?? 0;
    $inputTokens  = $decoded['usageMetadata']['promptTokenCount'] ?? 0;

    cf_zapisz_uzycie('content_forge_session', 'generate', (int) $inputTokens, (int) $usageTokens, (string) $finishReason, (string) $model, ['th' => (int) ($decoded['usageMetadata']['thoughtsTokenCount'] ?? 0), 'mv' => (string) ($decoded['modelVersion'] ?? '')]);

    if ($finishReason === 'MAX_TOKENS') {
        logError(new RuntimeException("Gemini MAX_TOKENS: output truncated at {$usageTokens} tokens."));
        throw new RuntimeException('AI wygenerowało zbyt długą odpowiedź (' . $usageTokens . ' tokenów) i została obcięta. Spróbuj z mniejszą liczbą tematów.', 502);
    }
    if ($finishReason === 'SAFETY') {
        logError(new RuntimeException("Gemini SAFETY block."));
        throw new RuntimeException('AI zablokowało odpowiedź z powodu filtrów bezpieczeństwa. Zmień kontekst i spróbuj ponownie.', 502);
    }
    if ($finishReason !== 'STOP') {
        logError(new RuntimeException("Gemini unexpected finishReason: {$finishReason}, tokens: {$usageTokens}"));
    }

    $text = $decoded['candidates'][0]['content']['parts'][0]['text'] ?? '';

    if (!is_string($text) || trim($text) === '') {
        // Log full response for debugging (up to 10KB)
        logRawResponse("finishReason={$finishReason} tokens={$usageTokens}\n" . mb_substr((string) $resp, 0, 10000));
        throw new RuntimeException('Gemini nie zwróciło treści (finishReason: ' . $finishReason . '). Spróbuj ponownie.', 502);
    }

    // Log successful generation stats
    $textLen = mb_strlen($text);
    logError(new RuntimeException("OK: finishReason={$finishReason}, outputTokens={$usageTokens}, textLen={$textLen}"));

    return trim($text);
}

// ─────────────────────────────────────────────────────────
// Shared helpers
// ─────────────────────────────────────────────────────────

function loadSystemPrompt(): string
{
    $path = __DIR__ . '/content-forge-session-system-prompt.txt';
    if (!is_file($path)) {
        throw new RuntimeException('Brak pliku system prompt dla Content Forge Session.', 500);
    }
    return (string) file_get_contents($path);
}

function loadGeminiConfig(): array
{
    $defaultPath = dirname(__DIR__) . '/../_private/gemini-config.php';
    $configPath  = getenv('GEMINI_CONFIG_PATH') ?: $defaultPath;
    $config      = [];

    if (is_file($configPath)) {
        $loaded = require $configPath;
        if (is_array($loaded)) $config = $loaded;
    }

    $apiKey = trim((string) ($config['api_key'] ?? getenv('GEMINI_API_KEY') ?? ''));
    /* Model bierzemy z konfiguracji, a nie z twardego wpisu. 'gemini-pro-latest'
       to alias, ktory zawsze wskazuje najnowszy model klasy Pro - dzieki temu
       narzedzie przechodzi na nowsza wersje bez ruszania kodu. Twardy wpis
       'gemini-2.5-pro' zamrazal je na jednej generacji. */
    $model  = trim((string) ($config['model'] ?? getenv('GEMINI_MODEL') ?? 'gemini-pro-latest'));

    if ($apiKey === '') {
        throw new RuntimeException('Brakuje konfiguracji Gemini API.', 500);
    }

    return ['api_key' => $apiKey, 'model' => $model];
}

function loadBibliaProfile(): string
{
    // Jedno zrodlo dla wszystkich generatorow - patrz api/biblia-context.php.
    require_once __DIR__ . '/biblia-context.php';
    return cf_biblia_context();
}

function loadVoiceDna(): string
{
    try {
        if (!function_exists('is_user_logged_in') || !is_user_logged_in()) return '';

        $uid = get_current_user_id();
        $pid = isset($_GET['pid']) ? max(0, (int) $_GET['pid']) : 0;

        $dbCfg = require dirname(__DIR__) . '/../db-config.php';
        $pdo   = new PDO(
            'mysql:host=' . $dbCfg['host'] . ';dbname=' . $dbCfg['dbname'] . ';charset=' . $dbCfg['charset'],
            $dbCfg['user'], $dbCfg['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );

        $stmt = $pdo->prepare('SELECT data FROM user_tool_data WHERE wp_user_id = ? AND profile_id = ? AND tool_key = ?');
        $stmt->execute([$uid, $pid, 'voice_dna']);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) return '';

        $raw       = json_decode($row['data'], true) ?: [];
        $combinedPrompt = '';
        $styleName = '';

        // Nowy format multi-style
        if (!empty($raw['styles']) && is_array($raw['styles'])) {
            $idx = (int) ($raw['activeStyleIdx'] ?? 0);
            if (isset($raw['styles'][$idx]['combined_prompt'])) {
                $combinedPrompt = $raw['styles'][$idx]['combined_prompt'];
                $styleName = $raw['styles'][$idx]['name'] ?? '';
            } elseif (isset($raw['styles'][0]['combined_prompt'])) {
                $combinedPrompt = $raw['styles'][0]['combined_prompt'];
                $styleName = $raw['styles'][0]['name'] ?? '';
            }
        }
        // Fallback: stary format (backward compatibility)
        if (!$combinedPrompt && !empty($raw['combined_prompt'])) {
            $combinedPrompt = $raw['combined_prompt'];
            $styleName = 'default';
        }

        if (!$combinedPrompt) return '';
        return "═══ DNA GŁOSU: {$styleName} ═══\n{$combinedPrompt}\n═══ KONIEC DNA GŁOSU ═══";
    } catch (Throwable $e) {
        return '';
    }
}

function readJsonInput(int $maxBytes): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        throw new InvalidArgumentException('Brak danych wejściowych.', 400);
    }
    if (strlen($raw) > $maxBytes) {
        throw new InvalidArgumentException('Payload jest zbyt duży.', 413);
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        throw new InvalidArgumentException('Nieprawidłowy format danych JSON.', 400);
    }
    return $decoded;
}

function enforceOrigin(): void
{
    $allowed = [
        cf_origin_wlasny(),
    ];
    $origin  = $_SERVER['HTTP_ORIGIN']  ?? '';
    $referer = $_SERVER['HTTP_REFERER'] ?? '';

    $ok = false;
    foreach ($allowed as $a) {
        if ($origin === $a || str_starts_with($referer, $a)) { $ok = true; break; }
    }

    if (!$ok) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Niedozwolone źródło.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

function enforceRateLimit(int $limit, int $window): void
{
    $ip  = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $key = sys_get_temp_dir() . '/cfs_rl_' . md5($ip);
    $now = time();

    $data = ['count' => 0, 'start' => $now];
    if (is_file($key)) {
        $loaded = json_decode((string) file_get_contents($key), true);
        if (is_array($loaded)) $data = $loaded;
    }

    if ($now - $data['start'] > $window) {
        $data = ['count' => 0, 'start' => $now];
    }

    $data['count']++;
    file_put_contents($key, json_encode($data), LOCK_EX);

    if ($data['count'] > $limit) {
        http_response_code(429);
        echo json_encode(['ok' => false, 'error' => 'Zbyt wiele zapytań. Poczekaj chwilę.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

function logRawResponse(string $raw): void
{
    $logPath = __DIR__ . '/logs/content-forge-session.log';
    @file_put_contents($logPath, date('Y-m-d H:i:s') . "\n" . mb_substr($raw, 0, 15000) . "\n---\n", FILE_APPEND | LOCK_EX);
}

function logError(Throwable $e): void
{
    $logPath = __DIR__ . '/logs/content-forge-session.log';
    @file_put_contents($logPath, date('Y-m-d H:i:s') . " ERROR: " . $e->getMessage() . "\n---\n", FILE_APPEND | LOCK_EX);
}


/** Jedno zrodlo generacji miesiecznej sesji contentowej dla web i workera. */
function cf_cs_generacja(array $job): array
{
    $config  = loadGeminiConfig();
    $rawText = callGemini($config['api_key'], $config['model'], (string) $job['system'], (string) $job['user']);
    return ['ok' => true, 'data' => parseSessionJson($rawText), 'context' => $job['context']];
}
