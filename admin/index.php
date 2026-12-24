<?php
/*
 * Back-office de Gros Œuvre International.
 * Gère les réalisations, les articles, les offres d'emploi, les réglages et les comptes.
 * Les données sont dans /donnees (fermé au web). Le site lit /contenu.js, régénéré à chaque enregistrement.
 */
declare(strict_types=1);

const RACINE = __DIR__ . '/..';
const DONNEES = RACINE . '/donnees';
const IMG_CHANTIERS = RACINE . '/img/chantiers';
const GARDE = "<?php http_response_code(404); exit; ?>\n";
const ESSAIS_MAX = 5;
const BLOCAGE_MIN = 15;
const INACTIVITE_MAX = 7200;
/* Accès libre au back-office (sans mot de passe) tant que ceci vaut false.
   Passer à true pour activer la connexion avec mot de passe et double authentification. */
const AUTH_ACTIVE = false;

$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
session_name('goi_admin');
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Strict']);
session_start();

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'self'; img-src 'self' data: blob:; style-src 'self' 'unsafe-inline'; script-src 'self' 'unsafe-inline'; frame-ancestors 'none'");

if (!function_exists('mb_substr')) { function mb_substr($s, $a, $l = null) { return substr($s, $a, $l); } function mb_strlen($s) { return strlen($s); } }

/* ---------- stockage ---------- */
function lire(string $nom, $defaut) {
    $f = DONNEES . "/$nom.php";
    if (!is_file($f)) return $defaut;
    $t = file_get_contents($f);
    $t = substr($t, strpos($t, "\n") + 1);
    $v = json_decode($t, true);
    return $v === null ? $defaut : $v;
}
function ecrire(string $nom, $valeur): void {
    if (!is_dir(DONNEES)) mkdir(DONNEES, 0750, true);
    $f = DONNEES . "/$nom.php";
    $tmp = $f . '.' . bin2hex(random_bytes(4)) . '.tmp';
    file_put_contents($tmp, GARDE . json_encode($valeur, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), LOCK_EX);
    rename($tmp, $f);
}
function contenu(): array {
    $c = lire('contenu', null);
    if ($c === null) {
        $c = json_decode((string)file_get_contents(DONNEES . '/initial.json'), true) ?: [];
    }
    $c += ['chantiers' => [], 'articles' => [], 'postes' => [], 'reglages' => []];
    return $c;
}
function publier(array $c): void {
    /* garde une copie de la version précédente (30 dernières) */
    $hist = DONNEES . '/historique';
    if (!is_dir($hist)) mkdir($hist, 0750, true);
    if (is_file(DONNEES . '/contenu.php')) copy(DONNEES . '/contenu.php', $hist . '/contenu-' . date('Ymd-His') . '.php');
    $vieux = glob($hist . '/contenu-*.php') ?: [];
    sort($vieux);
    foreach (array_slice($vieux, 0, max(0, count($vieux) - 30)) as $v) @unlink($v);

    ecrire('contenu', $c);
    $js = 'window.GOI_DATA=' . json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . ";\n";
    $tmp = RACINE . '/contenu.js.' . bin2hex(random_bytes(4)) . '.tmp';
    file_put_contents($tmp, $js, LOCK_EX);
    rename($tmp, RACINE . '/contenu.js');
    nettoyer_photos($c);
}
function nettoyer_photos(array $c): void {
    if (!is_dir(IMG_CHANTIERS)) return;
    $utilisees = [];
    foreach ($c['chantiers'] as $ch) foreach ($ch['img'] ?? [] as $i) $utilisees[$i] = true;
    foreach (glob(IMG_CHANTIERS . '/*.webp') ?: [] as $f) {
        $nom = 'chantiers/' . basename($f, '.webp');
        if (!isset($utilisees[$nom]) && filemtime($f) < time() - 86400) @unlink($f);
    }
}

/* ---------- utilitaires ---------- */
function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function txt(string $k, int $max = 300): string {
    $v = trim((string)($_POST[$k] ?? ''));
    $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v) ?? '';
    return mb_substr($v, 0, $max);
}
function aller(string $p, string $msg = ''): void {
    if ($msg !== '') $_SESSION['flash'] = $msg;
    header('Location: ./' . ($p !== '' ? '?p=' . preg_replace('/[^a-z0-9&=_-]/i', '', $p) : ''));
    exit;
}
function csrf(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function champ_csrf(): string { return '<input type="hidden" name="csrf" value="' . h(csrf()) . '">'; }
function verifier_csrf(): void {
    if (!hash_equals(csrf(), (string)($_POST['csrf'] ?? ''))) { http_response_code(400); exit('Session expirée. Rechargez la page.'); }
}
function ip(): string { return $_SERVER['REMOTE_ADDR'] ?? '?'; }

/* ---------- limite des tentatives ---------- */
function bloque(): int {
    $t = lire('tentatives', [])[ip()] ?? null;
    if ($t && ($t['jusqua'] ?? 0) > time()) return (int)ceil(($t['jusqua'] - time()) / 60);
    return 0;
}
function echec(): void {
    $all = lire('tentatives', []);
    foreach ($all as $k => $v) if (($v['dernier'] ?? 0) < time() - 86400) unset($all[$k]);
    $t = $all[ip()] ?? ['n' => 0];
    $t['n'] = ($t['n'] ?? 0) + 1;
    $t['dernier'] = time();
    if ($t['n'] >= ESSAIS_MAX) { $t['jusqua'] = time() + BLOCAGE_MIN * 60; $t['n'] = 0; }
    $all[ip()] = $t;
    ecrire('tentatives', $all);
}
function reussite(): void { $all = lire('tentatives', []); unset($all[ip()]); ecrire('tentatives', $all); }

/* ---------- double authentification (TOTP, compatible Google Authenticator) ---------- */
function b32_encode(string $d): string {
    $a = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; $bits = ''; $o = '';
    foreach (str_split($d) as $c) $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
    foreach (str_split($bits, 5) as $b) $o .= $a[bindec(str_pad($b, 5, '0'))];
    return $o;
}
function b32_decode(string $s): string {
    $a = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; $bits = ''; $o = '';
    foreach (str_split(strtoupper($s)) as $c) { $p = strpos($a, $c); if ($p !== false) $bits .= str_pad(decbin($p), 5, '0', STR_PAD_LEFT); }
    foreach (str_split($bits, 8) as $b) if (strlen($b) === 8) $o .= chr(bindec($b));
    return $o;
}
function totp(string $secret, int $t): string {
    $h = hash_hmac('sha1', pack('J', $t), b32_decode($secret), true);
    $o = ord($h[19]) & 0xf;
    $n = ((ord($h[$o]) & 0x7f) << 24) | (ord($h[$o + 1]) << 16) | (ord($h[$o + 2]) << 8) | ord($h[$o + 3]);
    return str_pad((string)($n % 1000000), 6, '0', STR_PAD_LEFT);
}
function totp_ok(string $secret, string $code, int &$pas = 0): bool {
    $code = preg_replace('/\D/', '', $code) ?? '';
    if (strlen($code) !== 6) return false;
    $t = intdiv(time(), 30);
    for ($i = -1; $i <= 1; $i++) if (hash_equals(totp($secret, $t + $i), $code)) { $pas = $t + $i; return true; }
    return false;
}

/* ---------- comptes ---------- */
function comptes(): array { return lire('comptes', []); }
function moi(): ?array {
    $u = $_SESSION['u'] ?? null;
    if (!$u || empty($_SESSION['ok'])) return null;
    if (time() - ($_SESSION['vu'] ?? 0) > INACTIVITE_MAX) { session_unset(); return null; }
    $_SESSION['vu'] = time();
    return comptes()[$u] ?? null;
}

/* ================= ACTIONS ================= */
$a = $_POST['a'] ?? '';
$p = $_GET['p'] ?? 'realisations';
$cpts = comptes();

if ($a !== '') verifier_csrf();

/* installation : premier compte */
if (AUTH_ACTIVE && !$cpts) {
    $erreur = '';
    if ($a === 'installer') {
        $inst = lire('installation', []);
        $id = strtolower(txt('id', 40));
        $mdp = (string)($_POST['mdp'] ?? '');
        if ($m = bloque()) $erreur = "Trop d'essais. Réessayez dans $m min.";
        elseif (empty($inst['hash']) || !password_verify(strtoupper(trim((string)($_POST['code'] ?? ''))), $inst['hash'])) { echec(); $erreur = "Code d'installation incorrect."; }
        elseif (!preg_match('/^[a-z0-9._-]{3,40}$/', $id)) $erreur = 'Identifiant : 3 à 40 caractères (lettres, chiffres, point, tiret).';
        elseif (mb_strlen($mdp) < 10) $erreur = 'Le mot de passe doit faire au moins 10 caractères.';
        else {
            ecrire('comptes', [$id => ['id' => $id, 'nom' => txt('nom', 60) ?: $id, 'hash' => password_hash($mdp, PASSWORD_DEFAULT), 'totp' => '', 'cree' => date('c')]]);
            reussite();
            session_regenerate_id(true);
            $_SESSION = ['u' => $id, 'etape' => '2fa-config', 'vu' => time()];
            aller('');
        }
    }
    page_installation($erreur);
    exit;
}

/* connexion */
if ($a === 'connexion') {
    $id = strtolower(txt('id', 40));
    $c = $cpts[$id] ?? null;
    if ($m = bloque()) $_SESSION['flash'] = "Trop d'essais. Réessayez dans $m min.";
    elseif ($c && password_verify((string)($_POST['mdp'] ?? ''), $c['hash'])) {
        session_regenerate_id(true);
        $_SESSION = ['u' => $id, 'etape' => $c['totp'] ? '2fa' : '2fa-config', 'vu' => time()];
    } else { echec(); $_SESSION['flash'] = 'Identifiant ou mot de passe incorrect.'; }
    aller('');
}
if ($a === 'code' && ($_SESSION['etape'] ?? '') === '2fa') {
    $c = $cpts[$_SESSION['u']] ?? null;
    $pas = 0;
    if ($m = bloque()) $_SESSION['flash'] = "Trop d'essais. Réessayez dans $m min.";
    elseif ($c && totp_ok($c['totp'], (string)($_POST['code'] ?? ''), $pas) && $pas > (int)($c['dernier_pas'] ?? 0)) {
        $cpts[$c['id']]['dernier_pas'] = $pas; ecrire('comptes', $cpts); reussite();
        session_regenerate_id(true);
        $_SESSION['ok'] = 1; unset($_SESSION['etape']); $_SESSION['vu'] = time();
    } else { echec(); $_SESSION['flash'] = 'Code incorrect.'; }
    aller('');
}
if ($a === 'code-config' && ($_SESSION['etape'] ?? '') === '2fa-config' && !empty($_SESSION['secret'])) {
    $pas = 0;
    if (totp_ok($_SESSION['secret'], (string)($_POST['code'] ?? ''), $pas)) {
        $cpts[$_SESSION['u']]['totp'] = $_SESSION['secret']; $cpts[$_SESSION['u']]['dernier_pas'] = $pas;
        ecrire('comptes', $cpts);
        session_regenerate_id(true);
        unset($_SESSION['secret'], $_SESSION['etape']); $_SESSION['ok'] = 1; $_SESSION['vu'] = time();
        aller('', 'Double authentification activée. Bienvenue !');
    }
    aller('', 'Code incorrect. Vérifiez l\'heure de votre téléphone et réessayez.');
}
if ($a === 'deconnexion') { session_unset(); session_destroy(); header('Location: ./'); exit; }

$moi = AUTH_ACTIVE ? moi() : ['id' => 'libre', 'nom' => 'Accès libre', 'hash' => '', 'totp' => ''];
if (!$moi) {
    $etape = $_SESSION['etape'] ?? '';
    if ($etape === '2fa-config' && isset($cpts[$_SESSION['u'] ?? ''])) {
        if (empty($_SESSION['secret'])) $_SESSION['secret'] = b32_encode(random_bytes(20));
        page_2fa_config($cpts[$_SESSION['u']], $_SESSION['secret']);
    } elseif ($etape === '2fa') page_code();
    else page_connexion();
    exit;
}

/* ----- envoi de photo (appel JavaScript) ----- */
if ($a === 'photo') {
    header('Content-Type: application/json; charset=utf-8');
    $f = $_FILES['photo'] ?? null;
    if (!$f || $f['error'] !== UPLOAD_ERR_OK || $f['size'] > 15 * 1024 * 1024) { echo json_encode(['ok' => false, 'message' => 'Photo refusée (15 Mo maximum).']); exit; }
    $info = @getimagesize($f['tmp_name']);
    $types = [IMAGETYPE_JPEG => 'imagecreatefromjpeg', IMAGETYPE_PNG => 'imagecreatefrompng', IMAGETYPE_WEBP => 'imagecreatefromwebp'];
    if (!$info || !isset($types[$info[2]])) { echo json_encode(['ok' => false, 'message' => 'Format accepté : JPEG, PNG ou WebP.']); exit; }
    $src = @$types[$info[2]]($f['tmp_name']);
    if (!$src) { echo json_encode(['ok' => false, 'message' => 'Image illisible.']); exit; }
    if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $o = @exif_read_data($f['tmp_name'])['Orientation'] ?? 1;
        if ($o == 3) $src = imagerotate($src, 180, 0); elseif ($o == 6) $src = imagerotate($src, -90, 0); elseif ($o == 8) $src = imagerotate($src, 90, 0);
    }
    $w = imagesx($src); $hh = imagesy($src); $max = 1800;
    if ($w > $max || $hh > $max) {
        $k = $max / max($w, $hh); $nw = (int)round($w * $k); $nh = (int)round($hh * $k);
        $dst = imagecreatetruecolor($nw, $nh); imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $hh); imagedestroy($src); $src = $dst;
    }
    if (!is_dir(IMG_CHANTIERS)) mkdir(IMG_CHANTIERS, 0755, true);
    $nom = bin2hex(random_bytes(8));
    imagewebp($src, IMG_CHANTIERS . "/$nom.webp", 80);
    imagedestroy($src);
    echo json_encode(['ok' => true, 'nom' => "chantiers/$nom"]);
    exit;
}

/* ----- contenu ----- */
$c = contenu();
$liste = ['realisations' => 'chantiers', 'articles' => 'articles', 'postes' => 'postes'];
$TY = ['infra' => 'Infrastructures', 'public' => 'Bâtiments publics', 'com' => 'Commercial', 'res' => 'Résidentiel'];
$DOM = ['bat' => 'Bâtiment', 'route' => 'Routes et assainissement', 'elec' => 'Réseaux électriques', 'eau' => 'Forages', 'etan' => 'Étanchéité'];

if (in_array($a, ['monter', 'descendre', 'supprimer'], true) && isset($liste[$_POST['p'] ?? ''])) {
    $cle = $liste[$_POST['p']]; $i = (int)($_POST['i'] ?? -1); $L = $c[$cle];
    if (isset($L[$i])) {
        if ($a === 'supprimer') array_splice($L, $i, 1);
        elseif ($a === 'monter' && $i > 0) [$L[$i - 1], $L[$i]] = [$L[$i], $L[$i - 1]];
        elseif ($a === 'descendre' && $i < count($L) - 1) [$L[$i + 1], $L[$i]] = [$L[$i], $L[$i + 1]];
        $c[$cle] = array_values($L); publier($c);
    }
    aller($_POST['p'], $a === 'supprimer' ? 'Supprimé. Le site est à jour.' : '');
}
if ($a === 'chantier') {
    $imgs = array_values(array_filter((array)($_POST['img'] ?? []), fn($x) => is_string($x) && preg_match('#^(p\d{1,3}|chantiers/[a-f0-9]{16})$#', $x)));
    $ch = ['ty' => array_key_exists($_POST['ty'] ?? '', $TY) ? $_POST['ty'] : 'infra', 'd' => array_key_exists($_POST['d'] ?? '', $DOM) ? $_POST['d'] : 'bat',
        't' => txt('t', 160), 'c' => txt('c', 120), 'lieu' => txt('lieu', 160), 'an' => txt('an', 20), 'st' => ($_POST['st'] ?? '') === 'En cours' ? 'En cours' : 'Achevé',
        'x' => txt('x', 2000), 'img' => array_slice($imgs, 0, 20)];
    if ($ch['t'] === '' || !$ch['img']) { $_SESSION['flash'] = 'Il faut au moins un titre et une photo.'; $_SESSION['brouillon'] = $ch; aller('realisations&i=' . ($_POST['i'] ?? 'nouveau')); }
    $i = $_POST['i'] ?? '';
    if ($i === 'nouveau') array_unshift($c['chantiers'], $ch); elseif (isset($c['chantiers'][(int)$i])) $c['chantiers'][(int)$i] = $ch;
    publier($c); aller('realisations', 'Réalisation enregistrée. Le site est à jour.');
}
if ($a === 'article') {
    $ar = ['tag' => txt('tag', 40), 't' => txt('t', 160), 'intro' => txt('intro', 400), 'corps' => txt('corps', 20000)];
    $vid = txt('vid', 60);
    if ($vid !== '' && preg_match('/^[a-z0-9-]{1,60}$/', $vid) && is_file(RACINE . '/video/' . $vid . '.mp4')) $ar['vid'] = $vid;
    if ($ar['t'] === '' || $ar['corps'] === '') { $_SESSION['flash'] = 'Il faut un titre et un texte.'; $_SESSION['brouillon'] = $ar; aller('articles&i=' . ($_POST['i'] ?? 'nouveau')); }
    $i = $_POST['i'] ?? '';
    if ($i === 'nouveau') array_unshift($c['articles'], $ar); elseif (isset($c['articles'][(int)$i])) $c['articles'][(int)$i] = $ar;
    publier($c); aller('articles', 'Article enregistré. Le site est à jour.');
}
if ($a === 'poste') {
    $po = ['t' => txt('t', 120), 'lieu' => txt('lieu', 80), 'type' => txt('type', 40), 'desc' => txt('desc', 1500)];
    if ($po['t'] === '') { $_SESSION['flash'] = 'Il faut un intitulé de poste.'; aller('postes&i=' . ($_POST['i'] ?? 'nouveau')); }
    $i = $_POST['i'] ?? '';
    if ($i === 'nouveau') $c['postes'][] = $po; elseif (isset($c['postes'][(int)$i])) $c['postes'][(int)$i] = $po;
    publier($c); aller('postes', 'Offre enregistrée. Le site est à jour.');
}
if ($a === 'reglages') {
    $r = ['ga' => strtoupper(txt('ga', 20)), 'carte' => txt('carte', 200)];
    if ($r['ga'] !== '' && !preg_match('/^G-[A-Z0-9]{4,15}$/', $r['ga'])) aller('reglages', "L'identifiant Analytics doit ressembler à G-AB12CD34EF.");
    foreach (['linkedin', 'facebook', 'instagram', 'youtube'] as $k) {
        $u = txt($k, 300);
        if ($u !== '' && !preg_match('#^https://[^\s"<>]+$#', $u)) aller('reglages', "Le lien $k doit commencer par https://");
        $r[$k] = $u;
    }
    $c['reglages'] = $r; publier($c); aller('reglages', 'Réglages enregistrés. Le site est à jour.');
}
if (!AUTH_ACTIVE && in_array($a, ['compte-ajout', 'compte-suppr', 'mdp'], true)) aller('realisations');
if ($a === 'compte-ajout') {
    $id = strtolower(txt('id', 40)); $mdp = (string)($_POST['mdp'] ?? '');
    if (!preg_match('/^[a-z0-9._-]{3,40}$/', $id)) aller('comptes', 'Identifiant : 3 à 40 caractères (lettres, chiffres, point, tiret).');
    if (isset($cpts[$id])) aller('comptes', 'Cet identifiant existe déjà.');
    if (mb_strlen($mdp) < 10) aller('comptes', 'Le mot de passe doit faire au moins 10 caractères.');
    $cpts[$id] = ['id' => $id, 'nom' => txt('nom', 60) ?: $id, 'hash' => password_hash($mdp, PASSWORD_DEFAULT), 'totp' => '', 'cree' => date('c')];
    ecrire('comptes', $cpts); aller('comptes', "Compte créé. À sa première connexion, $id devra activer la double authentification.");
}
if ($a === 'compte-suppr') {
    $id = (string)($_POST['id'] ?? '');
    if ($id !== $moi['id'] && isset($cpts[$id])) { unset($cpts[$id]); ecrire('comptes', $cpts); }
    aller('comptes', 'Compte supprimé.');
}
if ($a === 'mdp') {
    $n = (string)($_POST['nouveau'] ?? '');
    if (!password_verify((string)($_POST['actuel'] ?? ''), $moi['hash'])) aller('comptes', 'Mot de passe actuel incorrect.');
    if (mb_strlen($n) < 10) aller('comptes', 'Le nouveau mot de passe doit faire au moins 10 caractères.');
    $cpts[$moi['id']]['hash'] = password_hash($n, PASSWORD_DEFAULT); ecrire('comptes', $cpts);
    aller('comptes', 'Mot de passe modifié.');
}
if ($a !== '') aller($p);

/* ================= PAGES ================= */
function debut(string $titre, ?array $moi = null, string $p = ''): void {
    $flash = $_SESSION['flash'] ?? ''; unset($_SESSION['flash']);
    echo '<!DOCTYPE html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>' . h($titre) . ' · Back-office GOI</title><link rel="icon" href="../img/emblem-240.png"><style>' . css() . '</style></head><body>';
    echo '<header class="top"><a class="brand" href="./"><img src="../img/logo-goi.svg" alt=""><span>Back-office</span></a>';
    if ($moi) {
        echo '<nav>';
        foreach (['realisations' => 'Réalisations', 'articles' => 'Articles', 'postes' => "Offres d'emploi", 'reglages' => 'Réglages'] + (AUTH_ACTIVE ? ['comptes' => 'Comptes'] : []) as $k => $v)
            echo '<a href="?p=' . $k . '"' . ($p === $k ? ' class="on"' : '') . '>' . h($v) . '</a>';
        echo '</nav><div class="me"><a href="../" target="_blank" rel="noopener">Voir le site ↗</a>' . (AUTH_ACTIVE ? '<form method="post">' . champ_csrf() . '<input type="hidden" name="a" value="deconnexion"><button class="lnk">Se déconnecter</button></form>' : '') . '</div>';
    }
    echo '</header><main>';
    if ($flash !== '') echo '<p class="flash" role="status">' . h($flash) . '</p>';
}
function fin(string $js = ''): void { echo '</main>' . ($js ? "<script>$js</script>" : '') . '</body></html>'; }

function page_installation(string $erreur): void {
    debut('Installation');
    echo '<section class="card narrow"><h1>Créer le premier compte</h1><p class="muted">Saisissez le code d\'installation fourni avec le site, puis choisissez votre identifiant et votre mot de passe. Vous activerez ensuite la double authentification avec votre téléphone.</p>';
    if ($erreur) echo '<p class="err">' . h($erreur) . '</p>';
    echo '<form method="post" class="f">' . champ_csrf() . '<input type="hidden" name="a" value="installer">
      <label>Code d\'installation<input name="code" required autocomplete="off" placeholder="XXXX-XXXX-XXXX-XXXX"></label>
      <label>Votre nom<input name="nom" autocomplete="name"></label>
      <label>Identifiant<input name="id" required autocomplete="username" placeholder="ex. karl"></label>
      <label>Mot de passe (10 caractères minimum)<input name="mdp" type="password" required minlength="10" autocomplete="new-password"></label>
      <button class="btn">Créer le compte</button></form></section>';
    fin();
}
function page_connexion(): void {
    debut('Connexion');
    echo '<section class="card narrow"><h1>Connexion</h1><form method="post" class="f">' . champ_csrf() . '<input type="hidden" name="a" value="connexion">
      <label>Identifiant<input name="id" required autocomplete="username" autofocus></label>
      <label>Mot de passe<input name="mdp" type="password" required autocomplete="current-password"></label>
      <button class="btn">Continuer</button></form></section>';
    fin();
}
function page_code(): void {
    debut('Code de vérification');
    echo '<section class="card narrow"><h1>Code de vérification</h1><p class="muted">Ouvrez votre application d\'authentification (Google Authenticator, Microsoft Authenticator…) et saisissez le code à 6 chiffres affiché pour « GOI back-office ».</p><form method="post" class="f">' . champ_csrf() . '<input type="hidden" name="a" value="code">
      <label>Code<input name="code" inputmode="numeric" pattern="[0-9 ]{6,7}" maxlength="7" required autocomplete="one-time-code" autofocus></label>
      <button class="btn">Se connecter</button></form>
      <form method="post">' . champ_csrf() . '<input type="hidden" name="a" value="deconnexion"><button class="lnk">Annuler</button></form></section>';
    fin();
}
function page_2fa_config(array $c, string $secret): void {
    $uri = 'otpauth://totp/' . rawurlencode('GOI back-office:' . $c['id']) . '?secret=' . $secret . '&issuer=' . rawurlencode('GOI back-office');
    debut('Double authentification');
    echo '<section class="card narrow"><h1>Activer la double authentification</h1>
      <ol class="steps"><li>Installez sur votre téléphone Google Authenticator ou Microsoft Authenticator.</li><li>Dans l\'application, touchez « + » puis « Scanner un code QR » et scannez ce code.</li><li>Saisissez ci-dessous le code à 6 chiffres affiché.</li></ol>
      <div id="qr" class="qr" data-uri="' . h($uri) . '"></div>
      <p class="muted small">Impossible de scanner ? Choisissez « Saisir une clé » et tapez : <code>' . h(trim(chunk_split($secret, 4, ' '))) . '</code></p>
      <form method="post" class="f">' . champ_csrf() . '<input type="hidden" name="a" value="code-config">
      <label>Code à 6 chiffres<input name="code" inputmode="numeric" maxlength="7" required autocomplete="one-time-code"></label>
      <button class="btn">Activer et entrer</button></form></section>';
    echo '<script src="qrcode.js"></script>';
    fin("var e=document.getElementById('qr');var q=qrcode(0,'M');q.addData(e.dataset.uri);q.make();e.innerHTML=q.createSvgTag({cellSize:5,margin:2,scalable:true});");
}

function boutons_ordre(string $p, int $i, int $n, string $nom): string {
    $f = fn($a, $lbl, $extra = '') => '<form method="post"' . $extra . '>' . champ_csrf() . '<input type="hidden" name="a" value="' . $a . '"><input type="hidden" name="p" value="' . $p . '"><input type="hidden" name="i" value="' . $i . '"><button class="mini" ' . ($a === 'supprimer' ? 'data-confirm="Supprimer « ' . h($nom) . ' » ?"' : '') . '>' . $lbl . '</button></form>';
    return '<div class="acts"><a class="mini" href="?p=' . $p . '&i=' . $i . '">Modifier</a>' . ($i > 0 ? $f('monter', '↑') : '') . ($i < $n - 1 ? $f('descendre', '↓') : '') . $f('supprimer', 'Supprimer') . '</div>';
}
$JS_CONFIRM = "document.addEventListener('click',function(e){var b=e.target.closest('[data-confirm]');if(b&&!confirm(b.dataset.confirm))e.preventDefault()});";

$i = $_GET['i'] ?? null;
$br = $_SESSION['brouillon'] ?? null; unset($_SESSION['brouillon']);

if ($p === 'realisations') {
    debut('Réalisations', $moi, $p);
    if ($i !== null) {
        $ch = $br ?? ($i === 'nouveau' ? ['ty' => 'infra', 'd' => 'bat', 't' => '', 'c' => '', 'lieu' => '', 'an' => date('Y'), 'st' => 'Achevé', 'x' => '', 'img' => []] : ($c['chantiers'][(int)$i] ?? null));
        if (!$ch) aller('realisations');
        $opt = fn($arr, $v) => implode('', array_map(fn($k) => '<option value="' . h($k) . '"' . ($k === $v ? ' selected' : '') . '>' . h($arr[$k]) . '</option>', array_keys($arr)));
        echo '<a class="back" href="?p=realisations">← Toutes les réalisations</a><section class="card"><h1>' . ($i === 'nouveau' ? 'Nouvelle réalisation' : 'Modifier la réalisation') . '</h1>
        <form method="post" class="f grid" id="fch">' . champ_csrf() . '<input type="hidden" name="a" value="chantier"><input type="hidden" name="i" value="' . h($i) . '">
        <label class="full">Titre du chantier<input name="t" required maxlength="160" value="' . h($ch['t']) . '"></label>
        <label>Type<select name="ty">' . $opt($TY, $ch['ty'] ?? 'infra') . '</select></label>
        <label>Métier<select name="d">' . $opt($DOM, $ch['d'] ?? 'bat') . '</select></label>
        <label>Maître d\'ouvrage<input name="c" maxlength="120" value="' . h($ch['c']) . '"></label>
        <label>Localisation<input name="lieu" maxlength="160" value="' . h($ch['lieu']) . '" placeholder="Ville · Ville"></label>
        <label>Année<input name="an" maxlength="20" value="' . h($ch['an']) . '" placeholder="2026 ou 2024–2026"></label>
        <label>Statut<select name="st"><option' . (($ch['st'] ?? '') !== 'En cours' ? ' selected' : '') . '>Achevé</option><option' . (($ch['st'] ?? '') === 'En cours' ? ' selected' : '') . '>En cours</option></select></label>
        <label class="full">Description des travaux<textarea name="x" rows="4" maxlength="2000">' . h($ch['x']) . '</textarea></label>
        <div class="full"><b class="lab">Photos</b><p class="muted small">La première photo sert de couverture. Les photos sont redimensionnées automatiquement.</p>
          <div class="photos" id="photos">';
        foreach ($ch['img'] as $im) echo '<figure><img src="../img/' . h($im) . '.webp?v=2" alt=""><input type="hidden" name="img[]" value="' . h($im) . '"><div><button type="button" class="mini" data-m="-1">←</button><button type="button" class="mini" data-m="1">→</button><button type="button" class="mini" data-x>✕</button></div></figure>';
        echo '</div><label class="up"><input type="file" id="fichiers" accept="image/jpeg,image/png,image/webp" multiple> + Ajouter des photos</label><p class="muted small" id="etat"></p></div>
        <div class="full"><button class="btn">Enregistrer et mettre en ligne</button></div></form></section>';
        $csrf = json_encode(csrf());
        fin(<<<JS
var ph=document.getElementById('photos'),etat=document.getElementById('etat'),busy=0;
ph.addEventListener('click',function(e){var b=e.target.closest('button');if(!b)return;var f=b.closest('figure');if(b.hasAttribute('data-x'))f.remove();else{var m=+b.dataset.m;if(m<0&&f.previousElementSibling)ph.insertBefore(f,f.previousElementSibling);if(m>0&&f.nextElementSibling)ph.insertBefore(f.nextElementSibling,f)}});
function reduire(file){return new Promise(function(ok){var u=URL.createObjectURL(file),im=new Image();im.onload=function(){var k=Math.min(1,1800/Math.max(im.width,im.height)),c=document.createElement('canvas');c.width=Math.round(im.width*k);c.height=Math.round(im.height*k);c.getContext('2d').drawImage(im,0,0,c.width,c.height);URL.revokeObjectURL(u);c.toBlob(function(b){ok(b||file)},'image/jpeg',.88)};im.onerror=function(){ok(file)};im.src=u})}
document.getElementById('fichiers').addEventListener('change',async function(e){var fs=[].slice.call(e.target.files);e.target.value='';
 for(var k=0;k<fs.length;k++){busy++;etat.textContent='Envoi de la photo '+(k+1)+' sur '+fs.length+'…';
  try{var b=await reduire(fs[k]);var fd=new FormData();fd.append('a','photo');fd.append('csrf',$csrf);fd.append('photo',b,'photo.jpg');
   var r=await fetch('./',{method:'POST',body:fd,credentials:'same-origin'});var j=await r.json();
   if(j.ok){var f=document.createElement('figure');f.innerHTML='<img alt=""><input type="hidden" name="img[]"><div><button type="button" class="mini" data-m="-1">←</button><button type="button" class="mini" data-m="1">→</button><button type="button" class="mini" data-x>✕</button></div>';f.querySelector('img').src='../img/'+j.nom+'.webp';f.querySelector('input').value=j.nom;ph.appendChild(f)}else etat.textContent=j.message}
  catch(err){etat.textContent='Envoi impossible. Vérifiez la connexion et réessayez.'}busy--}
 if(!busy&&etat.textContent.indexOf('Envoi de')===0)etat.textContent='Photos ajoutées. Pensez à enregistrer.'});
document.getElementById('fch').addEventListener('submit',function(e){if(busy){e.preventDefault();etat.textContent='Attendez la fin de l\'envoi des photos.'}});
JS);
        exit;
    }
    echo '<div class="head"><h1>Réalisations</h1><a class="btn" href="?p=realisations&i=nouveau">+ Ajouter une réalisation</a></div><p class="muted">L\'ordre ci-dessous est celui du site. Chaque enregistrement met le site à jour immédiatement.</p><ul class="rows">';
    $n = count($c['chantiers']);
    foreach ($c['chantiers'] as $k => $ch) echo '<li><img src="../img/' . h($ch['img'][0] ?? '') . '.webp?v=2" alt=""><div><b>' . h($ch['t']) . '</b><span>' . h(($TY[$ch['ty'] ?? ''] ?? '') . ' · ' . ($ch['lieu'] ?? '') . ' · ' . ($ch['an'] ?? '')) . '</span></div>' . boutons_ordre('realisations', $k, $n, $ch['t']) . '</li>';
    echo '</ul>'; fin($JS_CONFIRM); exit;
}

if ($p === 'articles') {
    debut('Articles', $moi, $p);
    if ($i !== null) {
        $ar = $br ?? ($i === 'nouveau' ? ['tag' => '', 't' => '', 'intro' => '', 'corps' => ''] : ($c['articles'][(int)$i] ?? null));
        if (!$ar) aller('articles');
        echo '<a class="back" href="?p=articles">← Tous les articles</a><section class="card"><h1>' . ($i === 'nouveau' ? 'Nouvel article' : 'Modifier l\'article') . '</h1>
        <form method="post" class="f">' . champ_csrf() . '<input type="hidden" name="a" value="article"><input type="hidden" name="i" value="' . h($i) . '">
        <label>Rubrique (ex. Béton armé)<input name="tag" maxlength="40" value="' . h($ar['tag']) . '"></label>
        <label>Titre<input name="t" required maxlength="160" value="' . h($ar['t']) . '"></label>
        <label>Résumé (affiché sur la carte de l\'article)<textarea name="intro" rows="3" maxlength="400">' . h($ar['intro']) . '</textarea></label>
        <label>Vidéo (facultatif)<select name="vid"><option value="">Aucune</option>' . implode('', array_map(fn($f) => '<option value="' . h($f) . '"' . (($ar['vid'] ?? '') === $f ? ' selected' : '') . '>' . h($f) . '</option>', array_map(fn($p) => basename($p, '.mp4'), glob(RACINE . '/video/*.mp4') ?: []))) . '</select><small>Les vidéos se trouvent dans le dossier « video » du site.</small></label>
        <label>Texte de l\'article<textarea name="corps" rows="18" required>' . h($ar['corps']) . '</textarea></label>
        <div class="aide"><b>Mise en forme</b> : laissez une ligne vide entre deux paragraphes. Commencez une ligne par <code>## </code> pour un intertitre, et par <code>- </code> pour une liste à puces.</div>
        <button class="btn">Enregistrer et mettre en ligne</button></form></section>';
        fin(); exit;
    }
    echo '<div class="head"><h1>Articles</h1><a class="btn" href="?p=articles&i=nouveau">+ Écrire un article</a></div><p class="muted">Page Expertise du site. Le premier article de la liste est affiché en premier.</p><ul class="rows">';
    $n = count($c['articles']);
    foreach ($c['articles'] as $k => $ar) echo '<li><div><b>' . h($ar['t']) . '</b><span>' . h($ar['tag']) . '</span></div>' . boutons_ordre('articles', $k, $n, $ar['t']) . '</li>';
    if (!$n) echo '<li class="muted">Aucun article.</li>';
    echo '</ul>'; fin($JS_CONFIRM); exit;
}

if ($p === 'postes') {
    debut("Offres d'emploi", $moi, $p);
    if ($i !== null) {
        $po = $i === 'nouveau' ? ['t' => '', 'lieu' => 'Cotonou', 'type' => '', 'desc' => ''] : ($c['postes'][(int)$i] ?? null);
        if (!$po) aller('postes');
        echo '<a class="back" href="?p=postes">← Toutes les offres</a><section class="card"><h1>' . ($i === 'nouveau' ? 'Nouvelle offre' : 'Modifier l\'offre') . '</h1>
        <form method="post" class="f grid">' . champ_csrf() . '<input type="hidden" name="a" value="poste"><input type="hidden" name="i" value="' . h($i) . '">
        <label class="full">Intitulé du poste<input name="t" required maxlength="120" value="' . h($po['t']) . '" placeholder="ex. Technicien réseaux HTA/BT"></label>
        <label>Lieu<input name="lieu" maxlength="80" value="' . h($po['lieu']) . '"></label>
        <label>Contrat<input name="type" maxlength="40" value="' . h($po['type']) . '" placeholder="CDI, CDD, stage…"></label>
        <label class="full">Description (missions, profil)<textarea name="desc" rows="6" maxlength="1500">' . h($po['desc'] ?? '') . '</textarea></label>
        <div class="full"><button class="btn">Enregistrer et mettre en ligne</button></div></form></section>';
        fin(); exit;
    }
    echo '<div class="head"><h1>Offres d\'emploi</h1><a class="btn" href="?p=postes&i=nouveau">+ Publier une offre</a></div><p class="muted">Affichées dans « Postes ouverts » sur la page Carrières. Supprimez une offre quand le poste est pourvu.</p><ul class="rows">';
    $n = count($c['postes']);
    foreach ($c['postes'] as $k => $po) echo '<li><div><b>' . h($po['t']) . '</b><span>' . h(trim(($po['lieu'] ?? '') . ' · ' . ($po['type'] ?? ''), ' ·')) . '</span></div>' . boutons_ordre('postes', $k, $n, $po['t']) . '</li>';
    if (!$n) echo '<li class="muted">Aucune offre en ligne. Le site affiche « Aucun poste ouvert en ce moment ».</li>';
    echo '</ul>'; fin($JS_CONFIRM); exit;
}

if ($p === 'reglages') {
    debut('Réglages', $moi, $p);
    $r = $c['reglages'] + ['ga' => '', 'carte' => '', 'linkedin' => '', 'facebook' => '', 'instagram' => '', 'youtube' => ''];
    echo '<section class="card"><h1>Réglages</h1><form method="post" class="f grid">' . champ_csrf() . '<input type="hidden" name="a" value="reglages">
      <label class="full">Identifiant Google Analytics 4<input name="ga" value="' . h($r['ga']) . '" placeholder="G-AB12CD34EF"><small>Une fois rempli, le bandeau cookies s\'affiche et la mesure démarre pour les visiteurs qui acceptent.</small></label>
      <label class="full">Adresse affichée sur la carte (page Contact)<input name="carte" value="' . h($r['carte']) . '" placeholder="Rue, quartier, Cotonou, Bénin"></label>
      <label>LinkedIn<input name="linkedin" type="url" value="' . h($r['linkedin']) . '" placeholder="https://"></label>
      <label>Facebook<input name="facebook" type="url" value="' . h($r['facebook']) . '" placeholder="https://"></label>
      <label>Instagram<input name="instagram" type="url" value="' . h($r['instagram']) . '" placeholder="https://"></label>
      <label>YouTube<input name="youtube" type="url" value="' . h($r['youtube']) . '" placeholder="https://"></label>
      <div class="full"><button class="btn">Enregistrer et mettre en ligne</button></div></form></section>';
    fin(); exit;
}

if ($p === 'comptes' && AUTH_ACTIVE) {
    debut('Comptes', $moi, $p);
    echo '<section class="card"><h1>Comptes</h1><ul class="rows">';
    foreach ($cpts as $u) {
        echo '<li><div><b>' . h($u['nom']) . '</b><span>' . h($u['id']) . ($u['totp'] ? ' · double authentification active' : ' · double authentification à activer') . ($u['id'] === $moi['id'] ? ' · vous' : '') . '</span></div>';
        if ($u['id'] !== $moi['id']) echo '<div class="acts"><form method="post">' . champ_csrf() . '<input type="hidden" name="a" value="compte-suppr"><input type="hidden" name="id" value="' . h($u['id']) . '"><button class="mini" data-confirm="Supprimer le compte ' . h($u['id']) . ' ?">Supprimer</button></form></div>';
        echo '</li>';
    }
    echo '</ul></section>
    <section class="card"><h2>Ajouter une personne</h2><form method="post" class="f grid">' . champ_csrf() . '<input type="hidden" name="a" value="compte-ajout">
      <label>Nom<input name="nom" maxlength="60"></label><label>Identifiant<input name="id" required maxlength="40" autocomplete="off"></label>
      <label class="full">Mot de passe provisoire (10 caractères minimum)<input name="mdp" type="password" required minlength="10" autocomplete="new-password"></label>
      <div class="full"><button class="btn">Créer le compte</button></div></form></section>
    <section class="card"><h2>Changer mon mot de passe</h2><form method="post" class="f grid">' . champ_csrf() . '<input type="hidden" name="a" value="mdp">
      <label>Mot de passe actuel<input name="actuel" type="password" required autocomplete="current-password"></label>
      <label>Nouveau mot de passe<input name="nouveau" type="password" required minlength="10" autocomplete="new-password"></label>
      <div class="full"><button class="btn">Modifier</button></div></form></section>';
    fin($JS_CONFIRM); exit;
}
aller('realisations');

function css(): string {
    return <<<CSS
*{box-sizing:border-box;margin:0;padding:0}body{font:15px/1.55 system-ui,-apple-system,"Segoe UI",sans-serif;background:#F4F5F6;color:#0E1722}
a{color:inherit}.top{background:#0E1722;color:#fff;display:flex;flex-wrap:wrap;align-items:center;gap:10px 22px;padding:12px 20px}
.brand{display:flex;align-items:center;gap:10px;text-decoration:none;font-weight:700}.brand img{height:30px}
.top nav{display:flex;flex-wrap:wrap;gap:4px;flex:1}.top nav a{padding:8px 12px;text-decoration:none;color:#C3CDD8;font-weight:600;border-bottom:2px solid transparent}
.top nav a.on{color:#fff;border-color:#EA7B30}.me{display:flex;gap:14px;align-items:center;font-size:.88rem}.me a{color:#C3CDD8}
main{max-width:980px;margin:0 auto;padding:24px 16px 60px}.card{background:#fff;border:1px solid rgba(14,23,34,.14);padding:24px;margin-bottom:20px}
.narrow{max-width:460px;margin:40px auto}h1{font-size:1.5rem;margin-bottom:12px}h2{font-size:1.15rem;margin-bottom:12px}
.muted{color:#4F5C6B}.small{font-size:.84rem}.head{display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:12px;margin-bottom:6px}
.f{display:flex;flex-direction:column;gap:14px;margin-top:10px}.f.grid{display:grid;grid-template-columns:1fr 1fr}.full{grid-column:1/-1}
label,.lab{display:flex;flex-direction:column;gap:6px;font-weight:600;font-size:.86rem}label small{font-weight:400;color:#4F5C6B}
input,select,textarea{font:inherit;font-weight:400;padding:11px 12px;border:1px solid rgba(14,23,34,.26);background:#F4F5F6;width:100%;border-radius:0}
input:focus,select:focus,textarea:focus{outline:2px solid #EA7B30;background:#fff}textarea{resize:vertical}
.btn{display:inline-block;background:#C4510E;color:#fff;border:0;padding:12px 20px;font:inherit;font-weight:600;cursor:pointer;text-decoration:none}.btn:hover{background:#A34109}
.mini{display:inline-block;background:#fff;border:1px solid rgba(14,23,34,.26);padding:6px 10px;font:inherit;font-size:.84rem;cursor:pointer;text-decoration:none;color:#0E1722}.mini:hover{border-color:#0E1722}
.lnk{background:none;border:0;color:#C3CDD8;font:inherit;text-decoration:underline;cursor:pointer}.card .lnk{color:#4F5C6B;margin-top:12px}
.flash{background:#FFF4EC;border-left:3px solid #C4510E;padding:12px 14px;margin-bottom:18px}.err{color:#A34109;font-weight:600;margin:8px 0}
.rows{list-style:none;margin-top:14px;background:#fff;border:1px solid rgba(14,23,34,.14)}.rows li{display:flex;align-items:center;gap:14px;padding:12px 14px;border-top:1px solid rgba(14,23,34,.1)}
.rows li:first-child{border-top:0}.rows img{width:72px;height:54px;object-fit:cover;flex:none;background:#0E1722}.rows li>div:first-of-type{flex:1;min-width:0}.rows b{display:block}.rows span{font-size:.84rem;color:#4F5C6B}
.acts{display:flex;flex-wrap:wrap;gap:6px;justify-content:flex-end}.acts form{display:inline}
.photos{display:grid;grid-template-columns:repeat(auto-fill,minmax(140px,1fr));gap:10px;margin:10px 0}.photos figure{background:#F4F5F6;border:1px solid rgba(14,23,34,.14)}
.photos figure:first-child{outline:2px solid #EA7B30}.photos img{width:100%;aspect-ratio:4/3;object-fit:cover;display:block}.photos figure div{display:flex;gap:4px;padding:6px;justify-content:center}
.up{display:inline-flex;align-self:flex-start;border:1px dashed rgba(14,23,34,.4);padding:12px 16px;cursor:pointer;font-weight:600}.up input{display:none}
.aide{background:#F4F5F6;padding:12px;font-size:.86rem}code{background:#E7EBEF;padding:1px 5px}.back{display:inline-block;margin-bottom:12px;font-size:.9rem}
.steps{padding-left:20px;margin:10px 0;display:flex;flex-direction:column;gap:6px}.qr{width:220px;margin:12px auto}.qr svg{width:100%;height:auto;display:block}
@media(max-width:640px){.f.grid{grid-template-columns:1fr}.rows li{flex-wrap:wrap}.acts{width:100%;justify-content:flex-start}.me{width:100%}}
CSS;
}
