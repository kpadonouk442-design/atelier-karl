<?php
/*
 * Envoi des formulaires du site Gros Œuvre International.
 * Hébergement OVH : la fonction mail() est disponible.
 * Pour changer la boîte qui reçoit les demandes, modifier DESTINATAIRE.
 */
const DESTINATAIRE = 'grosoeuvre@yahoo.fr';
const EXPEDITEUR   = 'noreply@grosoeuvreinter.com';
const TAILLE_CV_MAX = 5 * 1024 * 1024; // 5 Mo
const ENVOIS_MAX_HEURE = 10; // par adresse IP

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

function repondre(bool $ok, string $message, int $code = 200): void {
    http_response_code($code);
    echo json_encode(['ok' => $ok, 'message' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    repondre(false, 'Méthode non autorisée.', 405);
}

// Piège à robots : ce champ est invisible pour les visiteurs.
if (!empty($_POST['site_web'])) {
    repondre(true, 'Merci, votre message a bien été envoyé.');
}

// Limite simple : une demande toutes les 30 secondes par visiteur.
session_start();
$maintenant = time();
if (isset($_SESSION['dernier_envoi']) && $maintenant - $_SESSION['dernier_envoi'] < 30) {
    repondre(false, 'Merci de patienter quelques secondes avant un nouvel envoi.', 429);
}

/* Limite par adresse IP : la session seule se contourne en effaçant les cookies.
   L'adresse est stockée hachée, et oubliée au bout d'une heure. */
function envoi_autorise(): bool {
    $f = @fopen(__DIR__ . '/donnees/envois.php', 'c+');
    if (!$f) return true; // ne jamais perdre une vraie demande à cause du compteur
    flock($f, LOCK_EX);
    $garde = "<?php http_response_code(404); exit; ?>\n";
    $t = (string)stream_get_contents($f);
    $tous = json_decode(substr($t, strlen($garde)), true) ?: [];
    $limite = time() - 3600;
    foreach ($tous as $k => $dates) {
        $tous[$k] = array_values(array_filter($dates, fn($d) => $d > $limite));
        if (!$tous[$k]) unset($tous[$k]);
    }
    $cle = hash('sha256', $_SERVER['REMOTE_ADDR'] ?? '?');
    $ok = count($tous[$cle] ?? []) < ENVOIS_MAX_HEURE;
    if ($ok) $tous[$cle][] = time();
    ftruncate($f, 0);
    rewind($f);
    fwrite($f, $garde . json_encode($tous));
    fclose($f);
    return $ok;
}

function champ(string $nom, int $max = 200): string {
    $v = trim((string)($_POST[$nom] ?? ''));
    $v = str_replace(["\r", "\0"], '', $v);
    return mb_substr($v, 0, $max);
}
function ligne(string $v): string {
    // Aucune nouvelle ligne dans les valeurs courtes (protection des en-têtes).
    return trim(preg_replace('/[\n\t]+/', ' ', $v));
}

$type = champ('type', 20);
if (!in_array($type, ['devis', 'candidature'], true)) {
    repondre(false, 'Formulaire inconnu.', 400);
}
if (champ('consentement', 5) !== 'oui') {
    repondre(false, 'Merci de cocher la case de consentement.', 400);
}

$nom   = ligne(champ('nom', 120));
$tel   = ligne(champ('telephone', 40));
$email = ligne(champ('email', 160));
$msg   = champ('message', 5000);

if ($nom === '' || $tel === '') {
    repondre(false, 'Merci d\'indiquer votre nom et votre téléphone.', 400);
}
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    repondre(false, 'L\'adresse e-mail ne semble pas valide.', 400);
}

if ($type === 'devis') {
    if ($msg === '') repondre(false, 'Merci de décrire votre projet.', 400);
    $sujet = 'Demande de devis : ' . $nom;
    $corps = "Nouvelle demande de devis reçue sur grosoeuvreinter.com\n\n"
           . "Nom : $nom\n"
           . "Organisme : " . ligne(champ('organisme', 160)) . "\n"
           . "Téléphone : $tel\n"
           . "E-mail : $email\n"
           . "Type de projet : " . ligne(champ('projet', 80)) . "\n"
           . "Localisation : " . ligne(champ('lieu', 160)) . "\n\n"
           . "Message :\n$msg\n";
} else {
    $sujet = 'Candidature : ' . $nom;
    $corps = "Nouvelle candidature reçue sur grosoeuvreinter.com\n\n"
           . "Nom : $nom\n"
           . "Téléphone : $tel\n"
           . "E-mail : $email\n"
           . "Poste visé : " . ligne(champ('poste', 160)) . "\n\n"
           . "Parcours :\n$msg\n";
}

// Pièce jointe éventuelle (CV en PDF).
$pj = null;
if ($type === 'candidature' && isset($_FILES['cv']) && $_FILES['cv']['error'] !== UPLOAD_ERR_NO_FILE) {
    $f = $_FILES['cv'];
    if ($f['error'] !== UPLOAD_ERR_OK || $f['size'] > TAILLE_CV_MAX) {
        repondre(false, 'Le CV doit être un PDF de 5 Mo maximum.', 400);
    }
    $debut = file_get_contents($f['tmp_name'], false, null, 0, 5);
    if ($debut !== '%PDF-') {
        repondre(false, 'Le CV doit être un fichier PDF.', 400);
    }
    $nomFichier = preg_replace('/[^A-Za-z0-9._-]/', '_', basename($f['name'])) ?: 'cv.pdf';
    if (!preg_match('/\.pdf$/i', $nomFichier)) $nomFichier .= '.pdf';
    $pj = ['nom' => $nomFichier, 'data' => file_get_contents($f['tmp_name'])];
}

$entetes = [];
$entetes[] = 'From: Site Gros Œuvre International <' . EXPEDITEUR . '>';
if ($email !== '') $entetes[] = 'Reply-To: ' . $email;
$entetes[] = 'MIME-Version: 1.0';

if ($pj) {
    $frontiere = 'goi_' . bin2hex(random_bytes(12));
    $entetes[] = 'Content-Type: multipart/mixed; boundary="' . $frontiere . '"';
    $contenu  = "--$frontiere\r\n"
              . "Content-Type: text/plain; charset=UTF-8\r\n"
              . "Content-Transfer-Encoding: 8bit\r\n\r\n"
              . $corps . "\r\n"
              . "--$frontiere\r\n"
              . "Content-Type: application/pdf; name=\"{$pj['nom']}\"\r\n"
              . "Content-Transfer-Encoding: base64\r\n"
              . "Content-Disposition: attachment; filename=\"{$pj['nom']}\"\r\n\r\n"
              . chunk_split(base64_encode($pj['data'])) . "\r\n"
              . "--$frontiere--";
} else {
    $entetes[] = 'Content-Type: text/plain; charset=UTF-8';
    $entetes[] = 'Content-Transfer-Encoding: 8bit';
    $contenu = $corps;
}

if (!envoi_autorise()) {
    repondre(false, 'Trop de demandes envoyées depuis cette connexion. Appelez-nous au +229 97 82 77 47 ou écrivez sur WhatsApp.', 429);
}
$sujetEncode = '=?UTF-8?B?' . base64_encode($sujet) . '?=';
$ok = mail(DESTINATAIRE, $sujetEncode, $contenu, implode("\r\n", $entetes), '-f' . EXPEDITEUR);

if (!$ok) {
    repondre(false, 'L\'envoi a échoué. Appelez-nous au +229 97 82 77 47 ou écrivez sur WhatsApp.', 500);
}
$_SESSION['dernier_envoi'] = $maintenant;
repondre(true, $type === 'devis'
    ? 'Merci, votre demande a bien été envoyée. Nous vous recontactons rapidement.'
    : 'Merci, votre candidature a bien été envoyée.');
