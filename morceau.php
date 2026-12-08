<?php
/**
 * Tags ID3 (artiste, titre, pochette) d'un morceau de la bibliothèque audio.
 * Le bucket S3 n'envoie pas d'en-têtes CORS à ce domaine : on lit donc les
 * premiers Ko du fichier côté serveur. Limité au bucket (pas de SSRF).
 * GET /visionner/morceau/<chemin S3 sous musique/>.mp3  →  { artiste, titre, pochette (data URI|null) } ou 404.
 */
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: public, max-age=86400, s-maxage=604800');

const HOTE_AUTORISE = 'coworking-metz.s3.sbg.io.cloud.ovh.net';
const LECTURE_INITIALE = 262144;
const LECTURE_MAX = 4194304;

function fin(int $code, $corps): never
{
    http_response_code($code);
    if ($code >= 400) header('Cache-Control: public, max-age=300');
    echo json_encode($corps, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// /visionner/morceau/musique/Dossier/Fichier.mp3 : seuls les MP3 portent ces tags ; le chemin reste encodé
// tel que le client l'a écrit.
$chemin = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';
if (!preg_match('#/morceau/(musique/.+\.mp3)$#i', $chemin, $m) || str_contains(rawurldecode($m[1]), '..')) {
    fin(400, ['erreur' => 'chemin non autorisé']);
}
$url = 'https://' . HOTE_AUTORISE . '/' . $m[1];

$cache = sys_get_temp_dir() . '/visionner-morceau-v2-' . sha1($url) . '.json';
if (is_file($cache) && filemtime($cache) > time() - 86400 * 7) { readfile($cache); exit; }

function lire(string $url, int $n): string {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_USERAGENT => 'coworking-visionner/1.0', CURLOPT_HTTPHEADER => ['Range: bytes=0-' . ($n - 1)]]);
    $r = curl_exec($ch);
    $s = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return ($s === 200 || $s === 206) && is_string($r) ? substr($r, 0, $n) : '';
}
function s28(string $o, int $i): int { return ((ord($o[$i]) & 127) << 21) | ((ord($o[$i+1]) & 127) << 14) | ((ord($o[$i+2]) & 127) << 7) | (ord($o[$i+3]) & 127); }
function texte(string $c): string {
    $enc = ord($c[0] ?? "\0"); $t = substr($c, 1);
    $de = [0 => 'ISO-8859-1', 1 => 'UTF-16', 2 => 'UTF-16BE', 3 => 'UTF-8'][$enc] ?? 'UTF-8';
    $t = mb_convert_encoding($t, 'UTF-8', $de);
    return trim(str_replace("\0", ' / ', rtrim($t, "\0")));
}
function finChaine(string $o, int $d, int $enc): int {
    $l = $enc === 1 || $enc === 2; $n = strlen($o);
    for ($i = $d; $i < $n - ($l ? 1 : 0); $i += $l ? 2 : 1) if ($o[$i] === "\0" && (!$l || $o[$i+1] === "\0")) return $i;
    return $n;
}
function id3(string $o): ?array {
    if (strlen($o) < 10 || substr($o, 0, 3) !== 'ID3') return null;
    $v = ord($o[3]); if (!in_array($v, [2, 3, 4], true)) return null;
    $total = 10 + s28($o, 6); $pos = 10;
    if ($v >= 3 && (ord($o[5]) & 0x40)) $pos += $v === 4 ? s28($o, 10) : 4 + unpack('N', substr($o, 10, 4))[1];
    $idl = $v === 2 ? 3 : 4; $hl = $v === 2 ? 6 : 10; $fin = min($total, strlen($o));
    $r = ['titre' => '', 'artiste' => '', 'album' => '', 'annee' => '', 'image' => null];
    while ($pos + $hl <= $fin) {
        $id = substr($o, $pos, $idl);
        if (!preg_match('/^[A-Z0-9]+$/', $id)) break;
        if ($v === 2) $t = (ord($o[$pos+3]) << 16) | (ord($o[$pos+4]) << 8) | ord($o[$pos+5]);
        elseif ($v === 3) $t = unpack('N', substr($o, $pos + 4, 4))[1];
        else $t = s28($o, $pos + 4);
        $d = $pos + $hl;
        if ($t <= 0 || $d + $t > strlen($o)) break;
        $c = substr($o, $d, $t); $pos = $d + $t;
        if ($id === 'TIT2' || $id === 'TT2') $r['titre'] = texte($c);
        elseif ($id === 'TPE1' || $id === 'TP1') $r['artiste'] = texte($c);
        elseif ($id === 'TALB' || $id === 'TAL') $r['album'] = texte($c);
        elseif (in_array($id, ['TDRC', 'TYER', 'TYE'], true) && preg_match('/\\b(\\d{4})\\b/', texte($c), $y)) $r['annee'] = $y[1];
        elseif (($id === 'APIC' || $id === 'PIC') && !$r['image']) {
            $enc = ord($c[0]);
            if ($id === 'PIC') { $type = strtolower(substr($c, 1, 3)) === 'png' ? 'image/png' : 'image/jpeg'; $i = 4; }
            else { $f = finChaine($c, 1, 0); $type = strtolower(substr($c, 1, $f - 1)) ?: 'image/jpeg'; if (!str_contains($type, '/')) $type = "image/$type"; $i = $f + 1; }
            $i = finChaine($c, $i + 1, $enc); $i += ($enc === 1 || $enc === 2) ? 2 : 1;
            if ($i < strlen($c) && in_array($type, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) $r['image'] = [$type, substr($c, $i)];
        }
    }
    return ($r['titre'] || $r['artiste'] || $r['image']) ? $r : null;
}

$o = lire($url, LECTURE_INITIALE);
if (strlen($o) >= 10 && substr($o, 0, 3) === 'ID3') {
    $total = 10 + s28($o, 6);
    if ($total > strlen($o) && $total <= LECTURE_MAX) $o = lire($url, $total);
}
$t = id3($o);
if (!$t || (!$t['titre'] && !$t['artiste'])) fin(404, ['erreur' => 'aucun tag ID3 exploitable']);
$json = json_encode([
    'artiste' => $t['artiste'], 'titre' => $t['titre'], 'album' => $t['album'], 'annee' => $t['annee'],
    'pochette' => $t['image'] ? 'data:' . $t['image'][0] . ';base64,' . base64_encode($t['image'][1]) : null,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
@file_put_contents($cache, $json);
echo $json;
