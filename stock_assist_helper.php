<?php
// ============================================================
// AUCTION HUB GROUP — stock_assist_helper.php
// "Paste from a dealer" (Admin → Import Vehicles → Facebook & stock lists).
// The assistant pastes a partner dealer's listing text and uploads the photos.
// This file:
//   • rewrites the text into the Auction Hub format (title, specs, clean
//     description) — with the Groq model the news writer uses when a key is
//     set, otherwise with rules — and always scrubs dealer contact details,
//     links and finance offers afterwards;
//   • improves each photo without changing the vehicle: straighten (EXIF),
//     level the brightness and colour, a light sharpen, web size, clean JPEG.
// The result is a normal stock draft: nothing goes live until an admin
// checks it and publishes it.
// ============================================================

require_once __DIR__ . '/stock_import_helper.php';

const STOCK_ASSIST_MAX_SIDE = 1600;   // px, longest side of an improved photo

/** Removes what must never come across from a dealer: contacts, links, finance and pricing talk, emojis. */
function stockAssistScrub(string $s): string {
    $s = preg_replace('~https?://\S+|www\.\S+~iu', '', $s);
    $s = preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/iu', '', $s);
    // SA phone numbers: 082 123 4567 · 0821234567 · +27 82 123 4567 · 011-123-4567
    $s = preg_replace('/(?:\+?27|0)[\s\-.()]*\d{2}[\s\-.()]*\d{3}[\s\-.()]*\d{4}\b/u', '', $s);
    $s = preg_replace('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{FE0F}\x{200D}]/u', '', $s);
    $s = preg_replace('/#\S+/u', '', $s);
    $lines = [];
    foreach (preg_split('/\R/u', $s) as $line) {
        $t = trim($line);
        // Drop lines that are about contacting or financing through the dealer
        if (preg_match('/\b(call|whats\s?app|wa\.me|sms|contact|inbox|dm|pm me|viewing by appointment|visit us|our (?:showroom|dealership|yard)|finance (?:available|arranged)|we finance|instal+ments?|p\/m\b|pm\b.*R\s?\d|per month|deposit (?:only|from)|trade[- ]?ins?|bad credit|blacklisted|no credit check|dealer|motors\b|auto(?:s)?\b sales|pty|ltd)\b/iu', $t)) continue;
        $lines[] = preg_replace('/\s{2,}/u', ' ', $t);
    }
    return trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)));
}

/** Rule-based rewrite: parse what is there and set it out the Auction Hub way. */
function stockAssistRules(string $text, array $makes): array {
    $p = parseVehicleText($text, $makes);
    $flat = ' ' . preg_replace('/\s+/u', ' ', stockAssistScrub($text)) . ' ';   // specs only from the cleaned text (not hashtags)
    $spec = [];
    if (preg_match('/\b(automatic|auto|manual|dct|cvt|dsg)\b/iu', $flat, $m)) $spec['transmission'] = in_array(strtolower($m[1]), ['manual'], true) ? 'Manual' : 'Automatic';
    if (preg_match('/\b(diesel|petrol|hybrid|electric)\b/iu', $flat, $m)) $spec['fuel'] = ucfirst(strtolower($m[1]));
    if (preg_match('/\b(\d\.\d)\s?(?:l|litre|liter|t|tsi|tdi|tfsi|d-?4d|gd-?6|vvti|turbo)?\b/iu', $flat, $m)) $spec['engine'] = $m[1];
    if (preg_match('/\b(white|black|silver|grey|gray|blue|red|green|brown|beige|gold|orange|yellow|maroon|bronze|champagne)\b/iu', $flat, $m)) $spec['colour'] = ucfirst(strtolower($m[1] === 'gray' ? 'grey' : $m[1]));
    if (preg_match('/\b(sedan|hatch(?:back)?|suv|bakkie|double[- ]?cab|single[- ]?cab|super[- ]?cab|extended cab|coupe|convertible|mpv|minibus|panel van|station wagon|crossover)\b/iu', $flat, $m)) $spec['body'] = ucwords(strtolower($m[1]));

    // Feature lines: short lines that read like equipment, after the scrub
    $features = [];
    foreach (preg_split('/\R/u', stockAssistScrub($text)) as $line) {
        $t = trim(preg_replace('/^[\-\*•·✓✔>]+\s*/u', '', $line));
        $t = trim(preg_replace('/!+/u', '', $t));
        // Skip prices, mileage, years and "Label: value" spec lines (already in Specifications)
        if ($t === '' || mb_strlen($t) > 70 || preg_match('/\bR\s?\d|\d\s?kms?\b|\bkms?\b|\b(19|20)\d{2}\b|^[\p{L} ]{2,20}:/iu', $t)) continue;
        if (preg_match('/[a-z]/iu', $t)) $features[] = ucfirst($t);
        if (count($features) >= 12) break;
    }
    $title = trim(preg_replace('/\s+/u', ' ', $p['title']));
    if ($p['year'] && !preg_match('/\b' . $p['year'] . '\b/', $title)) $title = $p['year'] . ' ' . $title;
    return $p + ['title' => mb_substr($title, 0, 120), 'spec' => $spec, 'features' => array_values(array_unique($features)), 'summary' => ''];
}

/** Dealer titles often come in capitals: "TOYOTA HILUX RAIDER" → "Toyota Hilux Raider"; keeps GD-6, D/CAB, XLT, 4X4. */
function stockAssistTitleCase(string $t): string {
    $letters = preg_replace('/[^\p{L}]/u', '', $t);
    if ($letters === '' || mb_strtoupper($letters) !== $letters) return $t;   // already mixed case
    return preg_replace_callback('/\b\p{Lu}{4,}\b/u', fn($m) => mb_convert_case(mb_strtolower($m[0]), MB_CASE_TITLE), $t);
}

/** AI rewrite with the Groq model the news writer uses. Returns [] when there is no key or the call fails. */
function stockAssistAi(string $text): array {
    if (!defined('GROQ_API_KEY') || GROQ_API_KEY === '' || !function_exists('curl_init')) return [];
    $system = 'You prepare vehicle listings for Auction Hub Group, a South African vehicle auction house. '
        . 'Rewrite a partner dealer\'s listing into our format. Use ONLY facts stated in the text: never invent or guess condition, history, '
        . 'service records, warranties, DEKRA results, accident status or features. Remove the dealer\'s name, branding, phone numbers, emails, '
        . 'links, addresses, prices per month, finance or deposit offers, trade-in offers and calls to action. Plain South African English, '
        . 'no emojis, no hashtags, no exclamation marks, no capitals for emphasis. Reply with JSON only: '
        . '{"title":"Year Make Model Variant","year":2019,"make":"Toyota","mileage":123000,"price":189900,"transmission":"Automatic|Manual|",'
        . '"fuel":"Petrol|Diesel|Hybrid|Electric|","engine":"2.8","colour":"","body":"","features":["short item", "..."],'
        . '"summary":"2-3 factual sentences describing the vehicle"}. Use null or "" for anything not stated. Price is the vehicle price in rand '
        . 'from the text, not a monthly amount.';
    $payload = ['model' => defined('GROQ_MODEL') ? GROQ_MODEL : 'llama-3.3-70b-versatile', 'temperature' => 0.2, 'max_tokens' => 900,
                'response_format' => ['type' => 'json_object'],
                'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => mb_substr($text, 0, 6000)]]];
    $ch = curl_init('https://api.groq.com/openai/v1/chat/completions');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 40,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . GROQ_API_KEY, 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode($payload)]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($resp === false || $code !== 200) { error_log('[AHG] stock assist AI: HTTP ' . $code); return []; }
    $j = json_decode((string)(json_decode($resp, true)['choices'][0]['message']['content'] ?? ''), true);
    return is_array($j) && !empty($j['title']) ? $j : [];
}

/**
 * The listing in the Auction Hub format. $makes is [id => name].
 * Returns title, year, make_id, mileage, price, description and 'ai' (true when the AI wrote it).
 */
function stockAssistRewrite(string $text, array $makes): array {
    $rules = stockAssistRules($text, $makes);
    $ai = stockAssistAi($text);
    $out = $rules;
    if ($ai) {
        $out['title']   = mb_substr(trim((string)$ai['title']), 0, 120) ?: $rules['title'];
        $out['year']    = (int)($ai['year'] ?? 0) ?: $rules['year'];
        $out['mileage'] = (int)preg_replace('/\D/', '', (string)($ai['mileage'] ?? '')) ?: $rules['mileage'];
        $aiPrice = (float)preg_replace('/[^\d.]/', '', (string)($ai['price'] ?? ''));
        $out['price']   = $aiPrice >= 5000 ? $aiPrice : $rules['price'];
        if (!empty($ai['make'])) foreach ($makes as $id => $name) if (strcasecmp($name, trim($ai['make'])) === 0) { $out['make_id'] = (int)$id; break; }
        foreach (['transmission', 'fuel', 'engine', 'colour', 'body'] as $k) if (!empty($ai[$k]) && is_string($ai[$k])) $out['spec'][$k] = trim($ai[$k]);
        $out['features'] = array_values(array_filter(array_map(fn($f) => trim((string)$f), (array)($ai['features'] ?? [])))) ?: $rules['features'];
        $out['summary']  = trim((string)($ai['summary'] ?? ''));
    }
    // Description in the house style; every piece goes through the scrub, whoever wrote it
    $specLabels = ['transmission' => 'Transmission', 'fuel' => 'Fuel', 'engine' => 'Engine', 'colour' => 'Colour', 'body' => 'Body'];
    $lines = [];
    if ($out['summary'] !== '') $lines[] = stockAssistScrub($out['summary']);
    $specs = [];
    if ($out['year'])    $specs[] = 'Year: ' . $out['year'];
    if ($out['mileage']) $specs[] = 'Mileage: ' . number_format((int)$out['mileage'], 0, '.', ' ') . ' km';
    foreach ($specLabels as $k => $l) if (!empty($out['spec'][$k])) $specs[] = $l . ': ' . stockAssistScrub((string)$out['spec'][$k]);
    if ($specs) $lines[] = "Specifications\n" . implode("\n", array_map(fn($s) => '• ' . $s, $specs));
    $feats = array_filter(array_map('stockAssistScrub', array_slice($out['features'], 0, 14)));
    if ($feats) $lines[] = "Features\n" . implode("\n", array_map(fn($s) => '• ' . $s, $feats));
    $lines[] = 'View this vehicle and its full DEKRA report at our office before you buy. Sold voetstoots.';
    $out['description'] = implode("\n\n", $lines);
    $out['title'] = stockAssistTitleCase(stockAssistScrub($out['title']) ?: $rules['title']);
    $out['ai'] = (bool)$ai;
    return $out;
}

/**
 * Improves one photo in place without changing the vehicle: straighten from EXIF, gentle auto-levels
 * per colour channel (1% clip), a light sharpen, longest side at most STOCK_ASSIST_MAX_SIDE, clean
 * progressive JPEG (metadata removed). The untouched original is kept next to it as o01.jpg etc.
 * Returns the new file name (always .jpg) or '' when the image could not be read.
 */
function stockAssistEnhance(string $dir, string $file): string {
    if (!function_exists('imagecreatetruecolor')) return '';
    $src = "$dir/$file";
    $info = @getimagesize($src);
    if (!$info) return '';
    $im = match ($info[2]) {
        IMAGETYPE_JPEG => @imagecreatefromjpeg($src),
        IMAGETYPE_PNG  => @imagecreatefrompng($src),
        IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($src) : false,
        default => false,
    };
    if (!$im) return '';
    // Straighten phone photos
    if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $o = (int)(@exif_read_data($src)['Orientation'] ?? 1);
        if ($o === 3) $im = imagerotate($im, 180, 0);
        elseif ($o === 6) $im = imagerotate($im, -90, 0);
        elseif ($o === 8) $im = imagerotate($im, 90, 0);
    }
    $w = imagesx($im); $h = imagesy($im);
    // Web size (never enlarged: enlarging only blurs)
    $scale = min(1.0, STOCK_ASSIST_MAX_SIDE / max($w, $h));
    $nw = max(1, (int)round($w * $scale)); $nh = max(1, (int)round($h * $scale));
    $out = imagecreatetruecolor($nw, $nh);
    imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
    imagecopyresampled($out, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);
    imagedestroy($im);

    // Auto-levels: per channel, stretch the 1st–99th percentile, blended 60% so it stays natural
    $hist = [array_fill(0, 256, 0), array_fill(0, 256, 0), array_fill(0, 256, 0)];
    $step = max(1, (int)floor(sqrt($nw * $nh / 40000)));
    $n = 0;
    for ($y = 0; $y < $nh; $y += $step) for ($x = 0; $x < $nw; $x += $step) {
        $c = imagecolorat($out, $x, $y);
        $hist[0][($c >> 16) & 255]++; $hist[1][($c >> 8) & 255]++; $hist[2][$c & 255]++; $n++;
    }
    $lut = [];
    foreach ($hist as $ch => $hg) {
        $lo = 0; $hi = 255; $acc = 0;
        for ($i = 0; $i < 256; $i++) { $acc += $hg[$i]; if ($acc > $n * 0.01) { $lo = $i; break; } }
        $acc = 0;
        for ($i = 255; $i >= 0; $i--) { $acc += $hg[$i]; if ($acc > $n * 0.01) { $hi = $i; break; } }
        if ($hi - $lo < 40) { $lo = 0; $hi = 255; }   // very flat image: leave it
        for ($i = 0; $i < 256; $i++) {
            $v = ($i - $lo) * 255 / max(1, $hi - $lo);
            $lut[$ch][$i] = (int)max(0, min(255, round($i + ($v - $i) * 0.6)));
        }
    }
    for ($y = 0; $y < $nh; $y++) for ($x = 0; $x < $nw; $x++) {
        $c = imagecolorat($out, $x, $y);
        imagesetpixel($out, $x, $y, ($lut[0][($c >> 16) & 255] << 16) | ($lut[1][($c >> 8) & 255] << 8) | $lut[2][$c & 255]);
    }
    // Light sharpen
    imageconvolution($out, [[0, -0.5, 0], [-0.5, 3, -0.5], [0, -0.5, 0]], 1, 0);

    $base = pathinfo($file, PATHINFO_FILENAME);          // "01"
    @rename($src, "$dir/o$base." . pathinfo($file, PATHINFO_EXTENSION));   // keep the original
    imageinterlace($out, true);
    $ok = imagejpeg($out, "$dir/$base.jpg", 86);
    imagedestroy($out);
    return $ok ? "$base.jpg" : '';
}

/** The dealer's original text, kept with the draft so the admin can compare before publishing. */
function stockAssistOriginal(int $draftId): string {
    $f = stockImportDir() . "/drafts/$draftId/dealer_original.txt";
    return is_file($f) ? (string)file_get_contents($f) : '';
}
