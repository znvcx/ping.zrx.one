<?php
/**
 * ping.zrx.one : compte les instances volontaires des applications libres de zrx.one.
 *
 *   POST /                {"instance","app","version","comptes","actifs_30j"}  une instance donne ses chiffres
 *   POST /                {"instance","app","version"}                         un logiciel PC, ou une app qui tait ses comptes
 *   POST /                {"instance","retirer":true}                          une instance se retire
 *   GET  /                la page publique des totaux
 *   GET  /?format=json    les mêmes totaux, avec l'historique par jour
 *
 * Aucune base de données : tout tient dans data/ping.php. Aucune adresse IP n'y est écrite.
 */
declare(strict_types=1);

const APPS = [
    'auto-improve-master' => 'Auto-Improve Master',
    'gamefinder' => 'GameFinder',
    'giftfinder' => 'GiftFinder',
    'hodag' => 'Hodag',
    'hwctrl' => 'HWCTRL',
    'icod' => 'ICOD',
    'learn2drive' => 'Learn2Drive',
    'moviefinder' => 'MovieFinder',
    'relicbox' => 'RelicBox',
    'solocial' => 'Solocial',
];
const PC = ['auto-improve-master', 'hodag', 'hwctrl', 'relicbox'];  // Logiciels PC : comptés à part, sans comptes.
const NO_ACCOUNTS = [...PC, 'icod'];                                // Leur nombre de comptes n'est ni demandé, ni gardé.
const SILENCE_DAYS = 30;        // Sans nouvelles depuis 30 jours, une instance est effacée.
const HISTORY_DAYS = 730;       // Totaux par jour, gardés deux ans.
const MAX_BODY = 1024;
const MAX_INSTANCES = 20000;    // Garde-fous contre les envois en masse, sans regarder les adresses IP.
const MAX_NEW_PER_HOUR = 200;
const MAX_ACCOUNTS = 100000;
// Le fichier commence par exit : même ouvert depuis un navigateur, il ne montre rien.
const GUARD = "<?php exit; ?>\n";

$dir = getenv('PING_DATA_DIR') ?: __DIR__ . '/data';
date_default_timezone_set('UTC');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

final class Refus extends Exception {}

function reply(int $status, array $data): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Lit les données sous verrou. Si $change est donné, écrit ce qu'il a modifié. */
function store(string $dir, ?callable $change = null): array
{
    if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
        throw new RuntimeException("dossier impossible à créer : $dir");
    }
    $lock = @fopen("$dir/verrou.php", 'c');
    if (!$lock || !flock($lock, $change ? LOCK_EX : LOCK_SH)) {
        throw new RuntimeException("dossier non modifiable : $dir");
    }
    try {
        $file = "$dir/ping.php";
        $data = ['instances' => [], 'jours' => [], 'nouvelles' => ['heure' => '', 'nombre' => 0]];
        if (is_file($file)) {
            $raw = file_get_contents($file);
            $read = is_string($raw) && str_starts_with($raw, GUARD) ? json_decode(substr($raw, strlen(GUARD)), true) : null;
            // Un fichier abîmé arrête tout : l'écraser perdrait l'historique.
            if (!is_array($read)) throw new RuntimeException("fichier illisible : $file");
            $data = $read + $data;
        }
        if ($change) {
            $change($data);
            $tmp = "$file.tmp.php";
            $body = GUARD . json_encode($data, JSON_THROW_ON_ERROR);
            if (file_put_contents($tmp, $body) !== strlen($body) || !rename($tmp, $file)) {
                throw new RuntimeException("écriture impossible : $file");
            }
        }
        return $data;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function alive(array $instances): array
{
    $limit = gmdate('Y-m-d', time() - SILENCE_DAYS * 86400);
    return array_filter($instances, fn(array $i) => $i['vu'] >= $limit);
}

/** Totaux par application : instances, comptes, comptes actifs. */
function totals(array $instances): array
{
    $out = [];
    foreach ($instances as $i) {
        $t = &$out[$i['app']];
        $t ??= ['instances' => 0, 'comptes' => 0, 'actifs' => 0];
        $t['instances']++;
        $t['comptes'] += $i['comptes'];
        $t['actifs'] += $i['actifs'];
        unset($t);
    }
    ksort($out);
    return $out;
}

function snapshot(array &$data): void
{
    $data['instances'] = alive($data['instances']);
    $data['jours'][gmdate('Y-m-d')] = totals($data['instances']);
    ksort($data['jours']);
    $data['jours'] = array_slice($data['jours'], -HISTORY_DAYS, null, true);
}

function count_field(array $in, string $key): int
{
    $v = $in[$key] ?? null;
    if (!is_int($v) || $v < 0 || $v > MAX_ACCOUNTS) throw new Refus("Champ « $key » invalide.");
    return $v;
}

function receive(string $dir): void
{
    $raw = file_get_contents('php://input', false, null, 0, MAX_BODY + 1);
    if ($raw === false || strlen($raw) > MAX_BODY) reply(413, ['erreur' => 'Envoi trop volumineux.']);
    $in = json_decode($raw, true);
    if (!is_array($in)) throw new Refus('JSON attendu.');
    $id = $in['instance'] ?? null;
    if (!is_string($id) || !preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $id)) throw new Refus('Champ « instance » invalide.');
    // Seule l'empreinte du numéro est gardée : lire le fichier ne permet pas de se faire passer pour une instance.
    $key = hash('sha256', $id);

    if (($in['retirer'] ?? false) === true) {
        store($dir, function (array &$data) use ($key) {
            unset($data['instances'][$key]);
            snapshot($data);
        });
        reply(200, ['ok' => true]);
    }

    $app = $in['app'] ?? null;
    if (!is_string($app) || !isset(APPS[$app])) throw new Refus('Application inconnue.');
    $version = $in['version'] ?? null;
    if (!is_string($version) || !preg_match('/^\d{1,4}\.\d{1,4}\.\d{1,4}$/D', $version)) throw new Refus('Champ « version » invalide.');
    $silent = in_array($app, NO_ACCOUNTS, true);
    $accounts = $silent ? 0 : count_field($in, 'comptes');
    $active = $silent ? 0 : count_field($in, 'actifs_30j');
    if ($active > $accounts) throw new Refus('Plus de comptes actifs que de comptes.');

    $full = false;
    store($dir, function (array &$data) use ($key, $app, $version, $accounts, $active, &$full) {
        if (!isset($data['instances'][$key])) {
            $hour = gmdate('Y-m-d H');
            if ($data['nouvelles']['heure'] !== $hour) $data['nouvelles'] = ['heure' => $hour, 'nombre' => 0];
            if ($data['nouvelles']['nombre'] >= MAX_NEW_PER_HOUR || count(alive($data['instances'])) >= MAX_INSTANCES) {
                $full = true;
                return;
            }
            $data['nouvelles']['nombre']++;
        }
        $data['instances'][$key] = ['app' => $app, 'version' => $version, 'comptes' => $accounts, 'actifs' => $active, 'vu' => gmdate('Y-m-d')];
        snapshot($data);
    });
    if ($full) reply(429, ['erreur' => 'Trop de nouvelles instances pour le moment.']);
    reply(200, ['ok' => true]);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
try {
    if ($method === 'POST') receive($dir);
    if ($method !== 'GET' && $method !== 'HEAD') {
        header('Allow: GET, HEAD, POST');
        reply(405, ['erreur' => 'Méthode non prise en charge.']);
    }
    $data = store($dir);
} catch (Refus $e) {
    reply(400, ['erreur' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('[ping] ' . $e->getMessage());
    reply(500, ['erreur' => 'Le service ne peut pas lire ou écrire ses données. Le détail est dans le journal PHP du serveur.']);
}

$instances = alive($data['instances']);
$byApp = totals($instances);
$pc = array_intersect_key($byApp, array_flip(PC));
$web = array_diff_key($byApp, $pc);
$installs = array_sum(array_column($pc, 'instances'));
$sum = fn(string $k): int => array_sum(array_column($web, $k));
$total = ['instances' => $sum('instances'), 'comptes' => $sum('comptes'), 'actifs' => $sum('actifs')];
$versions = [];
foreach ($instances as $i) $versions[$i['app']][$i['version']] = ($versions[$i['app']][$i['version']] ?? 0) + 1;
foreach ($versions as &$list) uksort($list, fn($a, $b) => version_compare((string) $b, (string) $a));
unset($list);

if (($_GET['format'] ?? '') === 'json') {
    reply(200, ['total' => $total, 'installations_pc' => $installs, 'applications' => (object) $byApp, 'versions' => (object) $versions, 'jours' => (object) $data['jours']]);
}

$e = fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$nf = fn(int $n): string => number_format($n, 0, ',', "\u{202F}");
$s = fn(int $n): string => $n > 1 ? 's' : '';
$name = fn(string $app): string => $e(APPS[$app] ?? $app) . '<small>' . $e(implode(', ', array_map(fn($v, $n) => "$v ($n)", array_keys($versions[$app]), $versions[$app]))) . '</small>';
$pcTitle = $nf($installs) . ' installation' . $s($installs) . ' active' . $s($installs) . ' sur PC';
header('Content-Type: text/html; charset=utf-8');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");
?>
<!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Combien d’utilisateurs ? | zrx.one</title>
<meta name="description" content="Combien de gens utilisent les logiciels libres de zrx.one, compté avec leur accord.">
<style>
:root { color-scheme: dark; --bg: #0a0d14; --text: #f3f5fa; --soft: #b9c2d3; --line: #283041; }
* { box-sizing: border-box; }
body { margin: 0; background: var(--bg); color: var(--text); font: 400 1.05rem/1.6 system-ui, sans-serif; }
main { max-width: 46rem; margin: 0 auto; padding: clamp(2.5rem, 8vw, 6rem) clamp(1.25rem, 5vw, 2rem); }
h1 { margin: 0 0 1.25rem; font-size: clamp(2rem, 1.3rem + 3vw, 3.3rem); font-weight: 300; line-height: 1.1; letter-spacing: -.03em; text-wrap: balance; }
h2 { margin: 3rem 0 .75rem; font-size: 1.25rem; font-weight: 600; }
p, li { color: var(--soft); text-wrap: pretty; }
ul { padding-left: 1.2rem; }
a { color: inherit; text-underline-offset: .25em; }
a:focus-visible { outline: 2px solid var(--text); outline-offset: 4px; }
.scroll { overflow-x: auto; }
table { width: 100%; border-collapse: collapse; font-variant-numeric: tabular-nums; }
th, td { padding: .7rem .5rem; border-bottom: 1px solid var(--line); text-align: right; vertical-align: top; }
th:first-child, td:first-child { padding-left: 0; text-align: left; }
thead th { color: var(--soft); font-size: .9rem; font-weight: 500; }
tbody th { font-weight: 600; }
small { display: block; color: var(--soft); font-weight: 400; }
</style>
</head>
<body>
<main>
<?php if (!$byApp): ?>
  <h1>Aucune instance ne s’est encore déclarée.</h1>
  <p>Les chiffres apparaîtront ici dès que quelqu’un acceptera de participer.</p>
<?php endif ?>
<?php if ($web): ?>
  <h1><?= $nf($total['instances']) ?> instance<?= $s($total['instances']) ?>, <?= $nf($total['actifs']) ?> compte<?= $s($total['actifs']) ?> actif<?= $s($total['actifs']) ?> en 30 jours</h1>
  <p>C’est un minimum : seules les instances dont l’administrateur a dit oui sont comptées. Une personne inscrite sur deux instances compte deux fois.</p>
  <div class="scroll"><table>
    <thead><tr><th scope="col">Application</th><th scope="col">Instances</th><th scope="col">Comptes</th><th scope="col">Actifs</th></tr></thead>
    <tbody>
<?php foreach ($web as $app => $t): ?>
      <tr><th scope="row"><?= $name($app) ?></th><td><?= $nf($t['instances']) ?></td><?php if (in_array($app, NO_ACCOUNTS, true)): ?><td colspan="2">non demandés</td><?php else: ?><td><?= $nf($t['comptes']) ?></td><td><?= $nf($t['actifs']) ?></td><?php endif ?></tr>
<?php endforeach ?>
    </tbody>
  </table></div>
<?php endif ?>
<?php if ($pc): ?>
  <?= $web ? "<h2>$pcTitle</h2>" : "<h1>$pcTitle</h1>" ?>

  <p>Des logiciels qui s’installent sur un ordinateur, sans compte. Une installation correspond à peu près à une personne. Là aussi, seules celles qui ont dit oui sont comptées.</p>
  <div class="scroll"><table>
    <thead><tr><th scope="col">Logiciel</th><th scope="col">Installations</th></tr></thead>
    <tbody>
<?php foreach ($pc as $app => $t): ?>
      <tr><th scope="row"><?= $name($app) ?></th><td><?= $nf($t['instances']) ?></td></tr>
<?php endforeach ?>
    </tbody>
  </table></div>
<?php endif ?>
<?php if ($byApp): ?>
  <p><small>Sous chaque nom : les versions installées, et leur nombre entre parenthèses.</small></p>
<?php endif ?>
  <h2>Ce qui est envoyé</h2>
  <p>Une fois par semaine au plus, si la personne qui a installé l’application l’a accepté :</p>
  <ul>
    <li>un numéro tiré au hasard, pour ne pas compter deux fois ;</li>
    <li>le nom de l’application et sa version ;</li>
    <li>pour les applications web, sauf ICOD : le nombre de comptes, et combien ont servi depuis 30 jours.</li>
  </ul>
  <p>Aucun nom, aucune adresse e-mail, aucun contenu, aucune adresse de site, rien sur l’ordinateur. L’adresse IP n’est pas enregistrée avec ces chiffres.</p>
  <p>Chacun peut arrêter à tout moment : son installation est alors retirée. Une installation silencieuse depuis <?= SILENCE_DAYS ?> jours l’est aussi.</p>
  <p><a href="https://zrx.one/">Voir les applications</a> · <a href="?format=json">Ces chiffres en JSON</a></p>
</main>
</body>
</html>
