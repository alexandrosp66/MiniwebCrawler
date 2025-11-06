<?php

declare(strict_types=1);
error_reporting(E_ALL & ~E_DEPRECATED);

$autoload = __DIR__ . '/vendor/autoload.php';
if (file_exists($autoload)) {
    require $autoload;
}

if (!function_exists('str_get_html') && class_exists(\voku\helper\HtmlDomParser::class)) {
    function str_get_html(string $html)
    {
        return \voku\helper\HtmlDomParser::str_get_html($html);
    }
}

// ---- 1) product sources

$URLsDir = __DIR__ . DIRECTORY_SEPARATOR . 'URLs';

if (!is_dir($URLsDir)) {
    fwrite(STDERR, "Δεν βρέθηκε ο φάκελος: $URLsDir\n");
    exit(1);
}

$URLS = [];
foreach (glob($URLsDir . DIRECTORY_SEPARATOR . '*.html') as $path) {
    $abs = realpath($path);
    if ($abs === false) {
        continue;
    }

    $URLS[] = 'file:///' . str_replace('\\', '/', $abs);
}

if (!$URLS) {
    fwrite(STDERR, "Δεν βρέθηκαν αρχεία HTML στον φάκελο: $URLsDir\n");
    exit(1);
}

// ---- 2) Logs
$LOG = __DIR__ . '/log.txt';
$log = function (string $lvl, string $msg) use ($LOG): void {
    file_put_contents($LOG, '[' . date('Y-m-d H:i:s') . "][$lvl] $msg\n", FILE_APPEND);
};

// ---- 3) SQLite ----
$pdo = new PDO('sqlite:' . __DIR__ . '/products.sqlite', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec('CREATE TABLE IF NOT EXISTS products (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  title TEXT,
  price TEXT,
  availability TEXT
)');

// ---- 4) Fetch helper ----
$fetch = function (string $url) {
    $attempts = 0;
    do {
        $attempts++;
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_USERAGENT => 'Mozilla/5.0 PHP-CLI-Scraper/1.0',
        ]);
        $out  = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($out !== false) {
            // For file:// there’s no HTTP code; accept as success
            $scheme = parse_url($url, PHP_URL_SCHEME);
            if ($scheme === 'file' || $code < 400) {
                return $out;
            }
        }
    } while ($attempts < 2);

    return null;
};

// ---- 5) Parse helper ----
$parse = function (string $html): array {
    $doc = str_get_html($html);
    $titleNode = $doc->find('.product-title', 0);
    $priceNode = $doc->find('.price', 0);
    $availNode = $doc->find('.availability', 0);

    $title = $titleNode ? trim($titleNode->plaintext) : null;
    $price = $priceNode ? trim($priceNode->plaintext) : null;
    $avail = $availNode ? trim($availNode->plaintext) : null;

    return ['title' => $title, 'price' => $price, 'availability' => $avail];
};

// ---- 6) Main loop ----
$stmt = $pdo->prepare('INSERT INTO products (title, price, availability) VALUES (?, ?, ?)');

foreach ($URLS as $u) {
    $html = $fetch($u);
    if ($html === null) {
        $log('ERROR', "Αποτυχία λήψης: $u");
        echo "ERROR $u\n";
        continue;
    }

    $data = $parse($html);
    foreach (['title', 'price', 'availability'] as $k) {
        if (!isset($data[$k]) || $data[$k] === null || $data[$k] === '') {
            $log('WARN', "Λείπει πεδίο ($k) για $u");
        }
    }
    try {
        $stmt->execute([
            $data['title'] ?? null,
            $data['price'] ?? null,
            $data['availability'] ?? null
        ]);
        echo "ΕΝΤΑΞΕΙ | Τίτλος: {$data['title']} | Τιμή: {$data['price']} | Διαθεσιμότητα: {$data['availability']}\n";
    } catch (Throwable $e) {
        $log('ERROR', 'Αποτυχία εισαγωγής στη βάση: ' . $e->getMessage());
        echo "ERROR | Προέκυψε σφάλμα κατά την αποθήκευση.\n";
    }
}
echo "Ολοκληρώθηκε.\n";
