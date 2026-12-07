<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 * GPL v3 or later.
 *
 * HTTP integration scenarios of emapiext, run from any machine against one Dolibarr instance.
 *
 *   php run.php --url=https://dolibarr.example.com --tool="docker exec -u www-data <container> php /path/to/tool.php" [--shared]
 *
 * --tool   command that runs tests/integration/tool.php inside the instance (modules, users, constants).
 * --shared shared instance: no module other than emapiext is enabled, no invoice is validated,
 *          no global constant is flipped; the scenarios that need them are reported as SKIP.
 * --no-validate  the validated, paid and abandoned test invoices get their status straight in
 *          the database instead of through the core: no trigger of another module runs, no
 *          invoice number is taken. For instances where other modules react to a validation.
 *
 * The script creates its data (prefix TEST-APIEXT) through the REST API, calls the endpoints,
 * checks by reading back, then deletes everything (tool.php cleanup). The expected exposure of
 * each endpoint comes from the registry of the module (matrix of the specification).
 * Exit code 0 when no check failed.
 */

if (php_sapi_name() !== 'cli') {
	exit(1);
}
error_reporting(E_ALL);
require_once dirname(dirname(__DIR__)).'/class/emapiextregistry.class.php';
require_once dirname(dirname(__DIR__)).'/class/emapiextdocuments.class.php';

$opt = getopt('', array('url:', 'tool:', 'shared', 'keep-module', 'no-validate'));
if (empty($opt['url']) || empty($opt['tool'])) {
	fwrite(STDERR, "usage: php run.php --url=<base url> --tool=\"<command running tool.php>\" [--shared] [--keep-module]\n");
	exit(1);
}
$BASE = rtrim($opt['url'], '/');
$TOOL = $opt['tool'];
$SHARED = isset($opt['shared']);
$NOVALIDATE = isset($opt['no-validate']);
$P = 'TEST-APIEXT';

$R = array('pass' => 0, 'fail' => 0, 'skip' => 0, 'info' => array(), 'fails' => array(), 'phperrors' => 0);

// ------------------------------------------------------------------ helpers

/**
 * Run tool.php inside the instance and decode its JSON answer.
 */
function tool($args)
{
	global $TOOL;
	$out = array();
	$code = 0;
	exec($TOOL.' '.$args.' 2>&1', $out, $code);
	$last = '';
	foreach ($out as $line) {
		// The answer is the last JSON line; warnings of the core may be printed after it.
		if (trim($line) !== '' && $line[0] === '{') {
			$last = $line;
		}
	}
	$json = json_decode($last, true);
	if ($code !== 0 || !is_array($json)) {
		echo "TOOL ERROR (".$args."): ".implode("\n", $out)."\n";
		return null;
	}
	return $json;
}

/**
 * One API call. Returns array(http code, decoded body, raw body).
 */
function api($method, $path, $key, $body = null)
{
	global $BASE, $R;
	$ch = curl_init($BASE.'/api/index.php'.$path);
	$headers = array('DOLAPIKEY: '.$key, 'Accept: application/json');
	curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
	curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
	curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
	curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
	curl_setopt($ch, CURLOPT_TIMEOUT, 120);
	if ($body !== null) {
		$headers[] = 'Content-Type: application/json';
		curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
	}
	curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
	$raw = (string) curl_exec($ch);
	$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
	curl_close($ch);
	$own = strpos($path, '/emapiext') === 0 || strpos($path, '/explorer') === 0;
	if ($own && preg_match('/(Fatal error|Warning|Notice|Deprecated|Parse error)<\/b>:|^(PHP )?(Fatal error|Warning|Notice|Deprecated):/m', $raw)) {
		$R['phperrors']++;
		echo "  PHP ERROR in answer of ".$method." ".$path.": ".substr(strip_tags($raw), 0, 300)."\n";
	}
	return array($code, json_decode($raw, true), $raw);
}

function msg($res)
{
	if (is_array($res[1]) && isset($res[1]['error']['message'])) {
		return (string) $res[1]['error']['message'];
	}
	return substr(preg_replace('/\s+/', ' ', $res[2]), 0, 200);
}

function ok($cond, $label, $detail = '')
{
	global $R;
	if ($cond) {
		$R['pass']++;
	} else {
		$R['fail']++;
		$R['fails'][] = $label.($detail !== '' ? ' — '.$detail : '');
		echo "  FAIL ".$label.($detail !== '' ? ' — '.$detail : '')."\n";
	}
	return (bool) $cond;
}

/** The call must answer this HTTP code. */
function expect($code, $res, $label)
{
	return ok($res[0] === $code, $label.' → '.$code, 'got '.$res[0].': '.msg($res));
}

function skip($label, $why)
{
	global $R;
	$R['skip']++;
	echo "  SKIP ".$label." (".$why.")\n";
}

function info($text)
{
	global $R;
	$R['info'][] = $text;
	echo "  INFO ".$text."\n";
}

function section($title)
{
	echo "== ".$title."\n";
}

/** Create an object with the core API; returns its id or 0. */
function create($path, $key, $body, $label)
{
	$res = api('POST', $path, $key, $body);
	if ($res[0] === 200 && (is_int($res[1]) || (is_string($res[1]) && ctype_digit($res[1])))) {
		return (int) $res[1];
	}
	if ($res[0] === 200 && is_array($res[1]) && isset($res[1]['id'])) {
		return (int) $res[1]['id'];
	}
	// The core prints PHP warnings before the id when display_errors is on (fields it reads
	// without checking): the id is the last thing printed.
	if ($res[0] >= 200 && $res[0] < 300 && preg_match('/(?:^|>|\s)(\d+)\s*$/', $res[2], $mm) && strpos($res[2], '<b>') !== false) {
		return (int) $mm[1];
	}
	if ($res[0] === 200 && trim($res[2]) === '') {
		// Some instances answer 200 with an empty body (another module printing nothing back
		// from a creation trigger): the object exists, find it.
		$q = $path.'?sortfield=t.rowid&sortorder=DESC&limit=1'.(isset($body['socid']) ? '&thirdparty_ids='.$body['socid'] : '');
		$list = api('GET', $q, $key);
		if ($list[0] === 200 && !empty($list[1][0]['id'])) {
			if (empty($GLOBALS['EMPTY_BODY_NOTED'])) {
				$GLOBALS['EMPTY_BODY_NOTED'] = 1;
				info('the core POST '.$path.' answers 200 with an empty body on this instance (not related to emapiext); the created object was found by listing');
			}
			return (int) $list[1][0]['id'];
		}
	}
	ok(false, 'fixture: '.$label, 'POST '.$path.' answered '.$res[0].': '.msg($res));
	return 0;
}

/** Log in to the web interface; returns the cookie file. */
function weblogin($login, $password)
{
	global $BASE;
	$jar = tempnam(sys_get_temp_dir(), 'apx');
	$html = web('GET', '/index.php', $jar);
	$token = preg_match('/name="token" value="([^"]+)"/', $html[1], $m) ? $m[1] : '';
	web('POST', '/index.php', $jar, array('token' => $token, 'actionlogin' => 'login', 'loginfunction' => 'loginfunction', 'username' => $login, 'password' => $password));
	return $jar;
}

/** One web page call with the session cookie. Returns array(code, body). */
function web($method, $path, $jar, $post = null)
{
	global $BASE;
	$ch = curl_init($BASE.$path);
	curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
	curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
	curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
	curl_setopt($ch, CURLOPT_COOKIEJAR, $jar);
	curl_setopt($ch, CURLOPT_COOKIEFILE, $jar);
	curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
	curl_setopt($ch, CURLOPT_TIMEOUT, 120);
	curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0 Safari/537.36');
	if ($method === 'POST') {
		curl_setopt($ch, CURLOPT_POST, true);
		curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query((array) $post));
	}
	$body = (string) curl_exec($ch);
	$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
	curl_close($ch);
	return array($code, $body);
}

function phpErrorsIn($html)
{
	return (bool) preg_match('/(Fatal error|Warning|Notice|Deprecated|Parse error)<\/b>:|Uncaught /', $html);
}

/** Keys of a decoded answer, or an empty list when the answer is not an object. */
function keys($value)
{
	return is_array($value) ? array_keys($value) : array();
}

// Whatever happens (a PHP error of this script included), the instance is cleaned.
$CLEANED = false;
register_shutdown_function(function () use (&$CLEANED, $opt) {
	if (!$CLEANED && !empty($GLOBALS['PREPARED'])) {
		echo "ABORTED before the end: cleaning the instance\n";
		tool('cleanup'.(isset($opt['keep-module']) ? ' --keep-module' : ''));
	}
});

// ------------------------------------------------------------------ preparation

section('Preparation');
$prep = tool('prepare'.($SHARED ? ' --shared' : ''));
if (!$prep) {
	echo "Cannot prepare the instance\n";
	exit(2);
}
$PREPARED = true;
$VERSION = $prep['version'];
$MAJOR = (int) $VERSION;
$ADMIN = $prep['admin'];
$K = $ADMIN['key'];
$MODS = $prep['modules'];
echo "Dolibarr ".$VERSION." / PHP ".$prep['php'].($SHARED ? ' (shared instance)' : '')."\n";
if (!empty($prep['log'])) {
	info('module activation: '.implode(' ; ', $prep['log']));
}
$has = function ($module) use ($MODS) {
	return in_array('MAIN_MODULE_'.$module, $MODS, true);
};
$registry = new EmapiextRegistry($VERSION);
sleep(3); // let opcache see the files of a module unzipped a moment ago

$now = time();
$socA = create('/thirdparties', $K, array('name' => $P.' Client A', 'client' => 1, 'fournisseur' => 1, 'code_client' => -1, 'code_fournisseur' => -1), 'third party A');
$socB = create('/thirdparties', $K, array('name' => $P.' Client B', 'client' => 1, 'fournisseur' => 1, 'code_client' => -1, 'code_fournisseur' => -1), 'third party B');
$users = tool('users '.$socA);
if (!$socA || !$socB || !$users) {
	echo "Cannot create the base fixtures\n";
	tool('cleanup'.(isset($opt['keep-module']) ? ' --keep-module' : ''));
	$CLEANED = true;
	exit(2);
}
$KL = $users['limited']['key'];   // read rights only
$KE = $users['external']['key'];  // external user of third party A, read + write rights
$KS = $users['sub']['key'];       // no right at all, subordinate of "limited"
$KT = $users['timekeeper']['key']; // project write, invoice read only

$srv = 0;
if ($has('SERVICE') || $has('PRODUCT')) {
	$srv = create('/products', $K, array('ref' => $P.'-SRV', 'label' => $P.' service', 'type' => $has('SERVICE') ? 1 : 0, 'price' => 80, 'tva_tx' => 21, 'status' => 1, 'status_buy' => 1), 'product');
}

$projA = $projB = $proj0 = $taskA = $taskB = $task0 = 0;
if ($has('PROJET')) {
	$projA = create('/projects', $K, array('ref' => $P.'-PA-'.$now, 'title' => $P.' project A', 'socid' => $socA, 'statut' => 1, 'status' => 1, 'public' => 1, 'usage_task' => 1, 'usage_bill_time' => 1), 'project A');
	$projB = create('/projects', $K, array('ref' => $P.'-PB-'.$now, 'title' => $P.' project B', 'socid' => $socB, 'statut' => 1, 'status' => 1, 'public' => 1, 'usage_task' => 1, 'usage_bill_time' => 1), 'project B');
	$proj0 = create('/projects', $K, array('ref' => $P.'-P0-'.$now, 'title' => $P.' project without third party', 'statut' => 1, 'status' => 1, 'public' => 1, 'usage_task' => 1), 'project 0');
	$taskA = create('/tasks', $K, array('ref' => $P.'-TA-'.$now, 'label' => $P.' task A', 'fk_project' => $projA, 'fk_task_parent' => 0), 'task A');
	$taskB = create('/tasks', $K, array('ref' => $P.'-TB-'.$now, 'label' => $P.' task B', 'fk_project' => $projB, 'fk_task_parent' => 0), 'task B');
	$task0 = create('/tasks', $K, array('ref' => $P.'-T0-'.$now, 'label' => $P.' task 0', 'fk_project' => $proj0, 'fk_task_parent' => 0), 'task 0');
}

/** Create a draft invoice with one line; returns array(id, line id). */
function invoice($socid, $key, $label)
{
	$id = create('/invoices', $key, array('socid' => $socid, 'type' => 0, 'date' => time(), 'note_private' => 'TEST-APIEXT '.$label,
		'lines' => array(array('desc' => 'TEST-APIEXT line', 'subprice' => 100, 'qty' => 1, 'tva_tx' => 21, 'product_type' => 1))), 'invoice '.$label);
	$line = 0;
	if ($id) {
		$res = api('GET', '/invoices/'.$id.'/lines', $key);
		if ($res[0] === 200 && !empty($res[1][0])) {
			$line = (int) (isset($res[1][0]['id']) ? $res[1][0]['id'] : $res[1][0]['rowid']);
		}
	}
	return array($id, $line);
}
$invD = $invD2 = $invB = $invV = $invPaid = $invAb = array(0, 0);
if ($has('FACTURE')) {
	$invD = invoice($socA, $K, 'draft');
	$invD2 = invoice($socA, $K, 'draft 2');
	$invB = invoice($socB, $K, 'draft B');
	if (!$SHARED && $NOVALIDATE) {
		$invV = invoice($socA, $K, 'validated');
		$invPaid = invoice($socA, $K, 'paid');
		$invAb = invoice($socA, $K, 'abandoned');
		$s1 = tool('status '.$invV[0].' 1');
		$s2 = tool('status '.$invPaid[0].' 2');
		$s3 = tool('status '.$invAb[0].' 3');
		ok($s1 && $s2 && $s3 && $s1['ok'] === 1 && $s2['ok'] === 1 && $s3['ok'] === 1, 'fixture: invoices with status validated, paid and abandoned (set in the database)');
		info('validated / paid / abandoned invoices: status set in the database (--no-validate), no core validation on this instance');
	} elseif (!$SHARED) {
		$invV = invoice($socA, $K, 'validated');
		expect(200, api('POST', '/invoices/'.$invV[0].'/validate', $K, array('notrigger' => 0)), 'fixture: validate invoice');
		$invPaid = invoice($socA, $K, 'paid');
		api('POST', '/invoices/'.$invPaid[0].'/validate', $K, array('notrigger' => 0));
		expect(200, api('POST', '/invoices/'.$invPaid[0].'/settopaid', $K, array()), 'fixture: invoice set to paid');
		$invAb = invoice($socA, $K, 'abandoned');
		api('POST', '/invoices/'.$invAb[0].'/validate', $K, array('notrigger' => 0));
		$ab = tool('abandon '.$invAb[0]);
		ok($ab && (int) $ab['status'] === 3, 'fixture: invoice abandoned (status 3)', json_encode($ab));
	}
}

// ------------------------------------------------------------------ 1. status

section('Status and exposure matrix');
$res = api('GET', '/emapiext/status', $K);
if (expect(200, $res, 'GET status')) {
	$st = $res[1];
	ok($st['module'] === 'emapiext' && $st['version'] === EmapiextRegistry::MODULE_VERSION, 'status: module and version');
	ok($st['dolibarr_version'] === EmapiextRegistry::normalizeVersion($VERSION), 'status: Dolibarr version without suffix', $st['dolibarr_version']);
	ok($st['php_version'] === $prep['php'], 'status: PHP version for an administrator');
	$stl = api('GET', '/emapiext/status', $KL);
	ok($stl[0] === 200 && !array_key_exists('php_version', $stl[1]) && count($stl[1]['endpoints']) === 15, 'status: no PHP version for a user who is not administrator', json_encode(array_keys((array) $stl[1])));
	ok(count($st['endpoints']) === 15, 'status: 15 endpoints', (string) count($st['endpoints']));
	$matrix = array();
	foreach ($st['endpoints'] as $e) {
		$matrix[$e['key']] = $e['active'] ? 'A' : '501';
		ok($e['active'] === $registry->isActive($e['key']), 'matrix: '.$e['key'].' is '.($registry->isActive($e['key']) ? 'active' : '501').' on '.$VERSION);
		ok($e['mode'] === 'auto', 'status: '.$e['key'].' in auto mode');
		ok(($e['kind'] === 'addition') === ($e['core_endpoint'] === null), 'status: core_endpoint of '.$e['key']);
	}
	echo "MATRIX ".$VERSION." ".json_encode($matrix)."\n";
	ok($matrix['users.signature'] === ($MAJOR >= 20 ? 'A' : '501'), 'matrix: users.signature exposed from 20');
	ok($matrix['tickets.delete'] === (($MAJOR >= 20 && $MAJOR < 25) ? 'A' : '501'), 'matrix: tickets.delete exposed from 20 to 24 (the core route works in 18, 19 and 25)');
}
expect(200, api('GET', '/emapiext/status', $KL), 'GET status with the limited user');
expect(200, api('GET', '/emapiext/status', $KE), 'GET status with the external user');
expect(200, api('GET', '/emapiext/status', $KS), 'GET status with a user without any right');
ok(api('GET', '/emapiext/status', 'wrong-key')[0] === 401, 'GET status without a valid key → 401');

// ------------------------------------------------------------------ 2. time spent

$lines = array();
if (!$has('PROJET')) {
	section('Time spent');
	expect(400, api('GET', '/emapiext/timespent', $K), 'timespent without the project module');
	skip('time spent scenarios', 'project module not enabled');
} else {
	section('Time spent: create, read, update');
	$res = api('POST', '/emapiext/timespent', $K, array('task_id' => $taskA, 'date' => '2026-11-04', 'duration' => 3600, 'note' => $P.' date only'));
	if (expect(200, $res, 'create: date only')) {
		$l = $res[1];
		$lines['a'] = (int) $l['id'];
		ok($l['with_hour'] === 0 && $l['date'] === '2026-11-04' && $l['datehour'] === '2026-11-04 12:00:00', 'create: date-only line stored at 12:00 without hour', json_encode($l));
		ok($l['task_id'] === $taskA && $l['project_id'] === $projA && $l['thirdparty_id'] === $socA, 'create: task, project and third party returned');
		ok($l['user_id'] === (int) $ADMIN['id'] && $l['duration'] === 3600 && $l['note'] === $P.' date only', 'create: user defaults to the caller, duration and note kept');
		ok($l['product_id'] === null && $l['invoice_id'] === null && $l['invoice_line_id'] === null, 'create: no product, no invoice');
		ok(keys($l) === array('id', 'task_id', 'project_id', 'thirdparty_id', 'date', 'datehour', 'with_hour', 'duration', 'user_id', 'product_id', 'note', 'invoice_id', 'invoice_line_id'), 'line has the documented shape');
	}
	$res = api('POST', '/emapiext/timespent', $K, array('task_id' => $taskA, 'date' => '2026-11-05 09:30:00', 'duration' => 2700, 'note' => $P.' with <b>hour</b><script>alert(1)</script>', 'user_id' => $users['limited']['id']));
	if (expect(200, $res, 'create: with hour')) {
		$lines['b'] = (int) $res[1]['id'];
		ok(strpos($res[1]['note'], '<') === false && strpos($res[1]['note'], $P.' with hour') === 0, 'create: tags removed from the note', json_encode($res[1]['note']));
		ok($res[1]['with_hour'] === 1 && $res[1]['datehour'] === '2026-11-05 09:30:00' && $res[1]['date'] === '2026-11-05', 'create: hour kept', json_encode($res[1]));
		ok($res[1]['user_id'] === (int) $users['limited']['id'], 'create: user_id honoured');
	}
	// The screens store the note without HTML and print it as it is: the API must not let a tag in.
	if (!empty($lines['b'])) {
		$res = api('PUT', '/emapiext/timespent/'.$lines['b'], $K, array('note' => $P." <img src=x onerror=alert(1)>first\nsecond <b>bold</b> <script>alert(2)</script>\"quoted\""));
		$n = ($res[0] === 200 && isset($res[1]['note'])) ? (string) $res[1]['note'] : '';
		ok($res[0] === 200 && strpos($n, '<') === false && strpos($n, 'first') !== false && strpos($n, "\n") !== false && strpos($n, 'bold') !== false && strpos($n, '"quoted"') !== false, 'update: tags removed from the note; text, line break and quotes kept', $res[0].' '.json_encode($n));
		expect(400, api('PUT', '/emapiext/timespent/'.$lines['b'], $K, array('note' => array('a'))), 'update: note that is not a string');
		expect(200, api('PUT', '/emapiext/timespent/'.$lines['b'], $K, array('note' => $P.' with hour')), 'update: note put back');
	}
	expect(400, api('POST', '/emapiext/timespent', $K, array('task_id' => $taskA, 'date' => '2026-11-06', 'duration' => 60, 'note' => array('a'))), 'create: note that is not a string');
	$body = array('task_id' => $taskA, 'date' => '2026-11-06', 'duration' => 1800, 'note' => $P.' product', 'progress' => 40);
	if ($srv) {
		$body['product_id'] = $srv;
	}
	$res = api('POST', '/emapiext/timespent', $K, $body);
	if (expect(200, $res, 'create: product and progress')) {
		$lines['c'] = (int) $res[1]['id'];
		ok($res[1]['product_id'] === ($srv ? $srv : null), 'create: product stored', json_encode($res[1]['product_id']));
		$t = api('GET', '/tasks/'.$taskA, $K);
		ok($t[0] === 200 && (int) $t[1]['progress'] === 40, 'create: progress of the task updated to 40', isset($t[1]['progress']) ? (string) $t[1]['progress'] : '');
	}
	$res = api('POST', '/emapiext/timespent', $K, array('task_id' => $task0, 'date' => '2026-11-07', 'duration' => 600, 'note' => $P.' no third party'));
	if (expect(200, $res, 'create: project without third party')) {
		$lines['z'] = (int) $res[1]['id'];
		ok($res[1]['thirdparty_id'] === null, 'thirdparty_id is null when the project has none');
	}
	$res = api('POST', '/emapiext/timespent', $K, array('task_id' => $taskB, 'date' => '2026-11-08', 'duration' => 900, 'note' => $P.' project B'));
	if (expect(200, $res, 'create: line on project B')) {
		$lines['B'] = (int) $res[1]['id'];
	}
	foreach (array('d', 'e', 'f') as $n) {
		$res = api('POST', '/emapiext/timespent', $K, array('task_id' => $taskA, 'date' => '2026-11-10', 'duration' => 300, 'note' => $P.' batch '.$n));
		$lines[$n] = $res[0] === 200 ? (int) $res[1]['id'] : 0;
	}
	ok($lines['d'] && $lines['e'] && $lines['f'], 'create: three lines for the batches');

	expect(404, api('POST', '/emapiext/timespent', $K, array('task_id' => 99999999, 'date' => '2026-11-04', 'duration' => 60)), 'create: unknown task');
	expect(400, api('POST', '/emapiext/timespent', $K, array('task_id' => 0, 'date' => '2026-11-04', 'duration' => 60)), 'create: task_id 0');
	expect(400, api('POST', '/emapiext/timespent', $K, array('task_id' => 'abc', 'date' => '2026-11-04', 'duration' => 60)), 'create: task_id abc');
	expect(400, api('POST', '/emapiext/timespent', $K, array('date' => '2026-11-04', 'duration' => 60)), 'create: task_id missing');
	expect(400, api('POST', '/emapiext/timespent', $K, array('task_id' => $taskA, 'date' => '04/11/2026', 'duration' => 60)), 'create: bad date');
	expect(400, api('POST', '/emapiext/timespent', $K, array('task_id' => $taskA, 'date' => '2026-02-30', 'duration' => 60)), 'create: impossible date');
	expect(400, api('POST', '/emapiext/timespent', $K, array('task_id' => $taskA, 'duration' => 60)), 'create: date missing');
	expect(400, api('POST', '/emapiext/timespent', $K, array('task_id' => $taskA, 'date' => '2026-11-04', 'duration' => 0)), 'create: duration 0');
	expect(400, api('POST', '/emapiext/timespent', $K, array('task_id' => $taskA, 'date' => '2026-11-04')), 'create: duration missing');
	expect(400, api('POST', '/emapiext/timespent', $K, array('task_id' => $taskA, 'date' => '2026-11-04', 'duration' => 60, 'progress' => 101)), 'create: progress 101');
	expect(400, api('POST', '/emapiext/timespent', $K, array('task_id' => $taskA, 'date' => '2026-11-04', 'duration' => 60, 'product_id' => 99999999)), 'create: unknown product');
	expect(400, api('POST', '/emapiext/timespent', $K, array('task_id' => $taskA, 'date' => '2026-11-04', 'duration' => 60, 'user_id' => 99999999)), 'create: unknown user');
	expect(400, api('POST', '/emapiext/timespent', $K, array('task_id' => $taskA, 'date' => '2026-11-04', 'duration' => 60, 'with_hour' => 1)), 'create: with_hour without a time');

	$res = api('GET', '/emapiext/timespent/'.$lines['c'], $K);
	expect(200, $res, 'get one line');
	$before = $res[1];
	expect(404, api('GET', '/emapiext/timespent/99999999', $K), 'get: unknown line');

	$res = api('PUT', '/emapiext/timespent/'.$lines['c'], $K, array('duration' => 2400));
	if (expect(200, $res, 'update: duration only')) {
		$exp = $before;
		$exp['duration'] = 2400;
		ok($res[1] === $exp, 'update: only the duration changed (note, date, product intact)', json_encode($res[1]));
	}
	$res = api('PUT', '/emapiext/timespent/'.$lines['c'], $K, array('note' => $P.' note changed'));
	if (expect(200, $res, 'update: note only')) {
		$exp = $before;
		$exp['duration'] = 2400;
		$exp['note'] = $P.' note changed';
		ok($res[1] === $exp, 'update: only the note changed', json_encode($res[1]));
	}
	$res = api('PUT', '/emapiext/timespent/'.$lines['c'], $K, array('date' => '2026-11-09 14:15:00'));
	if (expect(200, $res, 'update: date with hour')) {
		ok($res[1]['with_hour'] === 1 && $res[1]['datehour'] === '2026-11-09 14:15:00' && $res[1]['date'] === '2026-11-09' && $res[1]['note'] === $P.' note changed' && $res[1]['duration'] === 2400, 'update: date changed, note not emptied', json_encode($res[1]));
	}
	$res = api('PUT', '/emapiext/timespent/'.$lines['c'], $K, array('with_hour' => 0));
	if (expect(200, $res, 'update: with_hour only')) {
		ok($res[1]['with_hour'] === 0 && $res[1]['date'] === '2026-11-09' && $res[1]['datehour'] === '2026-11-09 12:00:00', 'update: back to a date-only line, same day', json_encode($res[1]));
	}
	if ($srv) {
		$res = api('PUT', '/emapiext/timespent/'.$lines['c'], $K, array('product_id' => 0));
		ok($res[0] === 200 && $res[1]['product_id'] === null && $res[1]['note'] === $P.' note changed', 'update: product_id 0 removes the product only', msg($res));
		$res = api('PUT', '/emapiext/timespent/'.$lines['c'], $K, array('product_id' => $srv));
		ok($res[0] === 200 && $res[1]['product_id'] === $srv, 'update: product set again', msg($res));
	}
	$res = api('PUT', '/emapiext/timespent/'.$lines['c'], $K, array('user_id' => $users['limited']['id']));
	ok($res[0] === 200 && $res[1]['user_id'] === (int) $users['limited']['id'] && $res[1]['duration'] === 2400, 'update: user only', msg($res));
	expect(400, api('PUT', '/emapiext/timespent/'.$lines['c'], $K, array()), 'update: nothing to update');
	expect(400, api('PUT', '/emapiext/timespent/'.$lines['c'], $K, array('unknown' => 1)), 'update: only an unknown field');
	expect(400, api('PUT', '/emapiext/timespent/'.$lines['c'], $K, array('duration' => -5)), 'update: bad duration');
	expect(400, api('PUT', '/emapiext/timespent/'.$lines['c'], $K, array('date' => 'yesterday')), 'update: bad date');
	expect(400, api('PUT', '/emapiext/timespent/'.$lines['c'], $K, array('product_id' => 99999999)), 'update: unknown product');
	expect(400, api('PUT', '/emapiext/timespent/'.$lines['c'], $K, array('user_id' => 0)), 'update: user_id 0');
	expect(404, api('PUT', '/emapiext/timespent/99999999', $K, array('duration' => 60)), 'update: unknown line');
	$res = api('GET', '/emapiext/timespent/'.$lines['c'], $K);
	ok($res[1]['duration'] === 2400 && $res[1]['note'] === $P.' note changed', 'refused updates changed nothing');

	// -------------------------------------------------------------- invoicing
	if (!$has('FACTURE')) {
		skip('invoice link scenarios', 'invoice module not enabled');
	} else {
		section('Time spent: link to an invoice');
		$res = api('POST', '/emapiext/timespent/'.$lines['a'].'/setinvoiced', $K, array('invoice_id' => $invD[0], 'invoice_line_id' => $invD[1]));
		if (expect(200, $res, 'setinvoiced: draft invoice with its line')) {
			ok($res[1]['invoice_id'] === $invD[0] && $res[1]['invoice_line_id'] === $invD[1], 'setinvoiced: link returned', json_encode($res[1]));
			$g = api('GET', '/emapiext/timespent/'.$lines['a'], $K);
			ok($g[1]['invoice_id'] === $invD[0] && $g[1]['invoice_line_id'] === $invD[1] && $g[1]['note'] === $P.' date only' && $g[1]['duration'] === 3600 && $g[1]['datehour'] === '2026-11-04 12:00:00' && $g[1]['with_hour'] === 0,
				'setinvoiced: read back, the other fields are intact', json_encode($g[1]));
		}
		$res = api('PUT', '/emapiext/timespent/'.$lines['a'], $K, array('note' => 'should not pass'));
		expect(409, $res, 'update of an invoiced line');
		$g = api('GET', '/emapiext/timespent/'.$lines['a'], $K);
		ok($g[1]['invoice_id'] === $invD[0] && $g[1]['invoice_line_id'] === $invD[1] && $g[1]['note'] === $P.' date only', 'update refused: link and note intact');

		expect(200, api('POST', '/emapiext/timespent/'.$lines['a'].'/setinvoiced', $K, array('invoice_id' => $invD[0])), 'setinvoiced: same invoice again');
		$g = api('GET', '/emapiext/timespent/'.$lines['a'], $K);
		ok($g[1]['invoice_id'] === $invD[0] && $g[1]['invoice_line_id'] === $invD[1], 'setinvoiced again without a line keeps the line');
		expect(409, api('POST', '/emapiext/timespent/'.$lines['a'].'/setinvoiced', $K, array('invoice_id' => $invD2[0])), 'setinvoiced: already linked to another invoice');
		expect(400, api('POST', '/emapiext/timespent/'.$lines['b'].'/setinvoiced', $K, array('invoice_id' => $invD[0], 'invoice_line_id' => $invD2[1])), 'setinvoiced: line of another invoice');
		expect(404, api('POST', '/emapiext/timespent/'.$lines['b'].'/setinvoiced', $K, array('invoice_id' => 99999999)), 'setinvoiced: unknown invoice');
		expect(404, api('POST', '/emapiext/timespent/'.$lines['b'].'/setinvoiced', $K, array('invoice_id' => $invD[0], 'invoice_line_id' => 99999999)), 'setinvoiced: unknown invoice line');
		expect(404, api('POST', '/emapiext/timespent/99999999/setinvoiced', $K, array('invoice_id' => $invD[0])), 'setinvoiced: unknown time spent line');
		expect(400, api('POST', '/emapiext/timespent/'.$lines['b'].'/setinvoiced', $K, array()), 'setinvoiced: invoice_id missing');
		expect(400, api('POST', '/emapiext/timespent/'.$lines['b'].'/setinvoiced', $K, array('invoice_id' => 0)), 'setinvoiced: invoice_id 0');
		expect(400, api('POST', '/emapiext/timespent/'.$lines['b'].'/setinvoiced', $K, array('invoice_id' => $invD[0], 'force' => 'maybe')), 'setinvoiced: bad force');

		expect(409, api('POST', '/emapiext/timespent/'.$lines['b'].'/setinvoiced', $K, array('invoice_id' => $invB[0])), 'setinvoiced: invoice of another third party');
		$g = api('GET', '/emapiext/timespent/'.$lines['b'], $K);
		ok($g[1]['invoice_id'] === null, 'third party mismatch: nothing linked');
		$res = api('POST', '/emapiext/timespent/'.$lines['b'].'/setinvoiced', $K, array('invoice_id' => $invB[0], 'force' => 1));
		ok($res[0] === 200 && $res[1]['invoice_id'] === $invB[0] && $res[1]['invoice_line_id'] === null, 'setinvoiced: another third party with force=1', msg($res));
		$res = api('POST', '/emapiext/timespent/'.$lines['b'].'/setinvoiced', $K, array('invoice_id' => $invB[0]));
		ok($res[0] === 200 && $res[1]['invoice_id'] === $invB[0], 'setinvoiced: same invoice again without force is idempotent (200)', msg($res));
		$res = api('POST', '/emapiext/timespent/'.$lines['z'].'/setinvoiced', $K, array('invoice_id' => $invD[0]));
		ok($res[0] === 200 && $res[1]['invoice_id'] === $invD[0], 'setinvoiced: project without third party accepted', msg($res));

		// invoice_line_id can be completed later on the same invoice
		$res = api('POST', '/emapiext/timespent/'.$lines['z'].'/setinvoiced', $K, array('invoice_id' => $invD[0], 'invoice_line_id' => $invD[1]));
		ok($res[0] === 200 && $res[1]['invoice_line_id'] === $invD[1], 'setinvoiced: same invoice, line id updated', msg($res));

		// Changing the invoicing state needs the right to write invoices, not only to read them.
		expect(403, api('POST', '/emapiext/timespent/'.$lines['a'].'/setnotinvoiced', $KT), 'invoice read only: setnotinvoiced on a linked line');
		expect(403, api('POST', '/emapiext/timespent/setnotinvoiced', $KT, array('ids' => array($lines['a']))), 'invoice read only: batch setnotinvoiced on a linked line');
		$g = api('GET', '/emapiext/timespent/'.$lines['a'], $K);
		ok($g[1]['invoice_id'] === $invD[0], 'invoice read only: the line is still linked');

		$res = api('POST', '/emapiext/timespent/'.$lines['a'].'/setnotinvoiced', $K);
		ok($res[0] === 200 && $res[1]['invoice_id'] === null && $res[1]['invoice_line_id'] === null, 'setnotinvoiced', msg($res));
		$res = api('POST', '/emapiext/timespent/'.$lines['a'].'/setnotinvoiced', $K);
		ok($res[0] === 200 && $res[1]['invoice_id'] === null, 'setnotinvoiced twice', msg($res));

		expect(403, api('POST', '/emapiext/timespent/'.$lines['a'].'/setinvoiced', $KT, array('invoice_id' => $invD[0])), 'invoice read only: setinvoiced');
		expect(403, api('POST', '/emapiext/timespent/setinvoiced', $KT, array('ids' => array($lines['a']), 'invoice_id' => $invD[0])), 'invoice read only: batch setinvoiced');
		$res = api('POST', '/emapiext/timespent/'.$lines['a'].'/setnotinvoiced', $KT);
		ok($res[0] === 200 && $res[1]['invoice_id'] === null, 'invoice read only: setnotinvoiced on a line that is not linked changes nothing (200)', msg($res));
		$g = api('GET', '/emapiext/timespent/'.$lines['a'], $K);
		ok($g[1]['invoice_id'] === null, 'invoice read only: nothing was linked');
		$g = api('GET', '/emapiext/timespent/'.$lines['a'], $K);
		ok($g[1]['invoice_id'] === null && $g[1]['note'] === $P.' date only' && $g[1]['duration'] === 3600 && $g[1]['datehour'] === '2026-11-04 12:00:00', 'setnotinvoiced: read back, the other fields are intact', json_encode($g[1]));
		expect(404, api('POST', '/emapiext/timespent/99999999/setnotinvoiced', $K), 'setnotinvoiced: unknown line');
		$res = api('PUT', '/emapiext/timespent/'.$lines['a'], $K, array('note' => $P.' date only'));
		expect(200, $res, 'update allowed again once unlinked');

		if ($SHARED) {
			skip('setinvoiced on a validated, a paid and an abandoned invoice', 'shared instance: no invoice is validated here');
		} else {
			$res = api('POST', '/emapiext/timespent/'.$lines['a'].'/setinvoiced', $K, array('invoice_id' => $invV[0], 'invoice_line_id' => $invV[1]));
			ok($res[0] === 200 && $res[1]['invoice_id'] === $invV[0], 'setinvoiced: validated invoice', msg($res));
			api('POST', '/emapiext/timespent/'.$lines['a'].'/setnotinvoiced', $K);
			$res = api('POST', '/emapiext/timespent/'.$lines['a'].'/setinvoiced', $K, array('invoice_id' => $invPaid[0]));
			ok($res[0] === 200 && $res[1]['invoice_id'] === $invPaid[0], 'setinvoiced: paid invoice', msg($res));
			$g = api('GET', '/emapiext/timespent/'.$lines['a'], $K);
			ok($g[1]['invoice_id'] === $invPaid[0], 'setinvoiced on a paid invoice: read back');
			api('POST', '/emapiext/timespent/'.$lines['a'].'/setnotinvoiced', $K);
			expect(409, api('POST', '/emapiext/timespent/'.$lines['a'].'/setinvoiced', $K, array('invoice_id' => $invAb[0])), 'setinvoiced: abandoned invoice');
			$g = api('GET', '/emapiext/timespent/'.$lines['a'], $K);
			ok($g[1]['invoice_id'] === null, 'abandoned invoice: nothing linked');
		}

		// Multi-company: an invoice of another entity exists but is refused; a line of a project of another entity is not found.
		tool('entity facture '.$invD2[0].' 97');
		expect(403, api('POST', '/emapiext/timespent/'.$lines['c'].'/setinvoiced', $K, array('invoice_id' => $invD2[0])), 'setinvoiced: invoice of another entity');
		tool('entity facture '.$invD2[0].' 1');
		tool('entity projet '.$proj0.' 97');
		expect(404, api('GET', '/emapiext/timespent/'.$lines['z'], $K), 'get: line of a project of another entity');
		$res = api('GET', '/emapiext/timespent?task_id='.$task0, $K);
		ok($res[0] === 200 && $res[1] === array(), 'list: lines of a project of another entity are not listed', msg($res));
		tool('entity projet '.$proj0.' 1');
		expect(200, api('GET', '/emapiext/timespent/'.$lines['z'], $K), 'get: line visible again once back in the entity');

		section('Time spent: batches');
		// d, e, f are free; b is linked to invoice B.
		$ids = array($lines['d'], $lines['e'], 99999999);
		$res = api('POST', '/emapiext/timespent/setinvoiced', $K, array('ids' => $ids, 'invoice_id' => $invD[0]));
		ok($res[0] === 404 && strpos(msg($res), '99999999') !== false, 'batch of 3 with an unknown id → 404 naming the id', $res[0].' '.msg($res));
		$ids = array($lines['d'], $lines['e'], $lines['b']);
		$res = api('POST', '/emapiext/timespent/setinvoiced', $K, array('ids' => $ids, 'invoice_id' => $invD[0]));
		ok($res[0] === 409 && strpos(msg($res), (string) $lines['b']) !== false, 'batch of 3 with a line linked elsewhere → 409 naming the id', $res[0].' '.msg($res));
		$gd = api('GET', '/emapiext/timespent/'.$lines['d'], $K);
		$ge = api('GET', '/emapiext/timespent/'.$lines['e'], $K);
		$gb = api('GET', '/emapiext/timespent/'.$lines['b'], $K);
		ok($gd[1]['invoice_id'] === null && $ge[1]['invoice_id'] === null && $gb[1]['invoice_id'] === $invB[0], 'failed batch: no line was modified');
		$ids = array($lines['d'], $lines['B'], $lines['e']);
		$res = api('POST', '/emapiext/timespent/setinvoiced', $K, array('ids' => $ids, 'invoice_id' => $invD[0]));
		expect(409, $res, 'batch with a line of another third party, without force');
		$gd = api('GET', '/emapiext/timespent/'.$lines['d'], $K);
		ok($gd[1]['invoice_id'] === null, 'failed batch (third party): first line rolled back');

		$ids = array($lines['d'], $lines['e'], $lines['f'], $lines['d']);
		$res = api('POST', '/emapiext/timespent/setinvoiced', $K, array('ids' => $ids, 'invoice_id' => $invD[0], 'invoice_line_id' => $invD[1]));
		if (expect(200, $res, 'batch setinvoiced of 3 lines (one id sent twice)')) {
			ok($res[1]['count'] === 3 && count($res[1]['lines']) === 3, 'batch: count 3, duplicates removed', json_encode($res[1]['count']));
			$all = true;
			foreach ($res[1]['lines'] as $l) {
				$all = $all && $l['invoice_id'] === $invD[0] && $l['invoice_line_id'] === $invD[1];
			}
			ok($all, 'batch: the three lines are linked');
		}
		$res = api('GET', '/emapiext/timespent?task_id='.$taskA.'&invoiced=0', $K);
		$idsNot = array();
		$clean = $res[0] === 200;
		foreach ((array) $res[1] as $l) {
			$idsNot[] = $l['id'];
			$clean = $clean && $l['invoice_id'] === null;
		}
		ok($clean && !in_array($lines['d'], $idsNot, true) && in_array($lines['a'], $idsNot, true), 'list invoiced=0: only lines that are not invoiced', json_encode($idsNot));
		$res = api('GET', '/emapiext/timespent?task_id='.$taskA.'&invoiced=1', $K);
		$idsInv = array();
		$clean = $res[0] === 200;
		foreach ((array) $res[1] as $l) {
			$idsInv[] = $l['id'];
			$clean = $clean && $l['invoice_id'] !== null;
		}
		sort($idsInv);
		$expInv = array($lines['b'], $lines['d'], $lines['e'], $lines['f']);
		sort($expInv);
		ok($clean && $idsInv === $expInv, 'list invoiced=1: exactly the invoiced lines of the task', json_encode($idsInv));

		$res = api('POST', '/emapiext/timespent/setnotinvoiced', $K, array('ids' => array($lines['d'], $lines['e'], 99999999)));
		expect(404, $res, 'batch setnotinvoiced with an unknown id');
		$gd = api('GET', '/emapiext/timespent/'.$lines['d'], $K);
		ok($gd[1]['invoice_id'] === $invD[0], 'failed batch setnotinvoiced: nothing unlinked');
		$res = api('POST', '/emapiext/timespent/setnotinvoiced', $K, array('ids' => array($lines['d'], $lines['e'], $lines['f'], $lines['a'])));
		if (expect(200, $res, 'batch setnotinvoiced (one line was not linked)')) {
			$all = $res[1]['count'] === 4;
			foreach ($res[1]['lines'] as $l) {
				$all = $all && $l['invoice_id'] === null && $l['invoice_line_id'] === null;
			}
			ok($all, 'batch setnotinvoiced: four lines unlinked');
		}
		expect(400, api('POST', '/emapiext/timespent/setinvoiced', $K, array('ids' => array(), 'invoice_id' => $invD[0])), 'batch: empty ids');
		expect(400, api('POST', '/emapiext/timespent/setinvoiced', $K, array('invoice_id' => $invD[0])), 'batch: ids missing');
		expect(400, api('POST', '/emapiext/timespent/setinvoiced', $K, array('ids' => range(1, 501), 'invoice_id' => $invD[0])), 'batch: 501 ids');
		expect(400, api('POST', '/emapiext/timespent/setinvoiced', $K, array('ids' => array($lines['d'], 0), 'invoice_id' => $invD[0])), 'batch: an id 0');
		expect(400, api('POST', '/emapiext/timespent/setinvoiced', $K, array('ids' => array($lines['d'], 'abc'), 'invoice_id' => $invD[0])), 'batch: an id abc');
		expect(400, api('POST', '/emapiext/timespent/setinvoiced', $K, array('ids' => array($lines['d']))), 'batch: invoice_id missing');
		expect(400, api('POST', '/emapiext/timespent/setnotinvoiced', $K, array('ids' => 'all')), 'batch setnotinvoiced: ids not an array');
		expect(400, api('POST', '/emapiext/timespent/setnotinvoiced', $K, array('ids' => range(1, 501))), 'batch setnotinvoiced: 501 ids');
		$gd = api('GET', '/emapiext/timespent/'.$lines['d'], $K);
		ok($gd[1]['invoice_id'] === null, 'refused batches changed nothing');

		// Confirmation asked by the specification: the core PUT erases the invoice link.
		api('POST', '/emapiext/timespent/'.$lines['f'].'/setinvoiced', $K, array('invoice_id' => $invD[0], 'invoice_line_id' => $invD[1]));
		$res = api('PUT', '/tasks/'.$taskA.'/timespent/'.$lines['f'], $K, array('date' => '2026-11-10 08:00:00', 'duration' => 300, 'user_id' => (int) $ADMIN['id'], 'note' => $P.' core put'));
		$g = api('GET', '/emapiext/timespent/'.$lines['f'], $K);
		info('core PUT /tasks/{id}/timespent/{tid} on an invoiced line answered '.$res[0].'; invoice link afterwards: '.json_encode($g[1]['invoice_id']).' / '.json_encode($g[1]['invoice_line_id']).' (was '.$invD[0].' / '.$invD[1].') => '.($g[1]['invoice_id'] === null ? 'CORE ERASES THE LINK' : 'core keeps the link'));
		api('POST', '/emapiext/timespent/'.$lines['f'].'/setnotinvoiced', $K);
	}

	section('Time spent: list');
	$res = api('GET', '/emapiext/timespent?task_id='.$taskA, $K);
	if (expect(200, $res, 'list by task')) {
		$got = array();
		foreach ($res[1] as $l) {
			$got[] = $l['id'];
		}
		$exp = array($lines['a'], $lines['b'], $lines['c'], $lines['d'], $lines['e'], $lines['f']);
		sort($exp);
		$sorted = $got;
		sort($sorted);
		ok($sorted === $exp, 'list by task: the six lines of the task', json_encode($got));
		$ordered = true;
		for ($i = 1; $i < count($res[1]); $i++) {
			$p = $res[1][$i - 1];
			$c = $res[1][$i];
			$ordered = $ordered && ($p['date'] > $c['date'] || ($p['date'] === $c['date'] && $p['id'] > $c['id']));
		}
		ok($ordered, 'list: sorted by date then id, descending');
	}
	$res = api('GET', '/emapiext/timespent?project_id='.$projA.'&limit=2', $K);
	ok($res[0] === 200 && count($res[1]) === 2, 'list: limit=2', msg($res));
	$res2 = api('GET', '/emapiext/timespent?project_id='.$projA.'&limit=2&page=1', $K);
	ok($res2[0] === 200 && count($res2[1]) === 2 && $res2[1][0]['id'] !== $res[1][0]['id'] && $res2[1][0]['id'] !== $res[1][1]['id'], 'list: page=1 gives the next lines');
	$res = api('GET', '/emapiext/timespent?task_id='.$taskA.'&user_id='.$users['limited']['id'], $K);
	$only = $res[0] === 200 && count($res[1]) >= 1;
	foreach ((array) $res[1] as $l) {
		$only = $only && $l['user_id'] === (int) $users['limited']['id'];
	}
	ok($only, 'list: filter by user');
	$res = api('GET', '/emapiext/timespent?task_id='.$taskA.'&date_start=2026-11-10&date_end=2026-11-10', $K);
	ok($res[0] === 200 && count($res[1]) === 3, 'list: date_start and date_end are inclusive', $res[0].' '.count((array) $res[1]));
	$res = api('GET', '/emapiext/timespent?task_id='.$taskA.'&date_end=2026-11-04', $K);
	ok($res[0] === 200 && count($res[1]) === 1 && $res[1][0]['id'] === $lines['a'], 'list: date_end alone');
	$res = api('GET', '/emapiext/timespent?project_id=99999999', $K);
	ok($res[0] === 200 && $res[1] === array(), 'list: unknown project gives an empty array, not 404', $res[0].' '.msg($res));
	$res = api('GET', '/emapiext/timespent?task_id=99999999', $K);
	ok($res[0] === 200 && $res[1] === array(), 'list: nothing found gives an empty array');
	foreach (array('limit=501', 'limit=0', 'limit=abc', 'page=-1', 'invoiced=2', 'invoiced=abc', 'project_id=abc', 'project_id=0', 'task_id=-1', 'user_id=abc', 'date_start=04/11/2026', 'date_end=2026-02-30',
		'date_start='.rawurlencode("2026-11-04' OR '1'='1")) as $q) {
		expect(400, api('GET', '/emapiext/timespent?'.$q, $K), 'list: '.rawurldecode($q));
	}
	$res = api('GET', '/emapiext/timespent?sqlfilters='.rawurlencode("(t.rowid:>:0)").'&task_id='.$taskA, $K);
	ok($res[0] === 200 && count($res[1]) === 6, 'list: an unknown parameter (sqlfilters) is ignored');
}

// ------------------------------------------------------------------ 3. documents

section('Documents: build');
$pdfBytes = "%PDF-1.4\n% ".$P." attached file\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n";
$docs = array(); // element => id
if ($has('FACTURE')) {
	$docs['invoice'] = $invD[0];
}
if ($has('FOURNISSEUR')) {
	$id = create('/supplierinvoices', $K, array('socid' => $socA, 'ref_supplier' => $P.'-SI-'.$now, 'date' => time(), 'note_private' => $P), 'supplier invoice');
	if ($id) {
		api('POST', '/supplierinvoices/'.$id.'/lines', $K, array('description' => $P.' line', 'pu_ht' => 50, 'qty' => 1, 'tva_tx' => 21, 'product_type' => 1));
		$docs['supplier_invoice'] = $id;
	}
	$id = create('/supplierorders', $K, array('socid' => $socA, 'note_private' => $P), 'supplier order');
	if ($id) {
		$docs['supplier_order'] = $id;
	}
}
if ($has('PROPALE')) {
	$id = create('/proposals', $K, array('socid' => $socA, 'date' => time(), 'note_private' => $P), 'proposal');
	if ($id) {
		$docs['proposal'] = $id;
	}
}
if ($has('COMMANDE')) {
	$id = create('/orders', $K, array('socid' => $socA, 'date' => time(), 'note_private' => $P), 'order');
	if ($id) {
		$docs['order'] = $id;
	}
}
if ($has('CONTRAT')) {
	$id = create('/contracts', $K, array('socid' => $socA, 'date_contrat' => time(), 'commercial_signature_id' => (int) $ADMIN['id'], 'commercial_suivi_id' => (int) $ADMIN['id'], 'note_private' => $P), 'contract');
	if ($id) {
		$docs['contract'] = $id;
	}
}
if ($has('FICHEINTER')) {
	$id = create('/interventions', $K, array('socid' => $socA, 'fk_project' => $projA, 'description' => $P.' intervention'), 'intervention');
	if ($id) {
		$docs['intervention'] = $id;
	}
}
if ($has('EXPENSEREPORT')) {
	$id = create('/expensereports', $K, array('fk_user_author' => (int) $ADMIN['id'], 'date_debut' => strtotime('2026-11-01'), 'date_fin' => strtotime('2026-11-30'), 'note_private' => $P), 'expense report');
	if ($id) {
		$docs['expensereport'] = $id;
	}
}
if ($has('PROJET')) {
	$docs['project'] = $projA;
}
if (!$SHARED) {
	$fx = tool('fixture '.$socA);
	if ($fx && $fx['supplier_proposal']) {
		$docs['supplier_proposal'] = (int) $fx['supplier_proposal'];
	}
	if ($fx && $fx['shipment']) {
		$docs['shipment'] = (int) $fx['shipment'];
	}
	if ($fx && $fx['errors']) {
		info('fixtures not created: '.implode(' ; ', $fx['errors']));
	}
}
$ticketDoc = 0;
if ($has('TICKET')) {
	$ticketDoc = create('/tickets', $K, array('subject' => $P.' ticket documents', 'message' => $P.' message', 'fk_soc' => $socA, 'type_code' => 'OTHER', 'severity_code' => 'NORMAL'), 'ticket');
}

$built = array();
foreach (array('invoice', 'supplier_invoice', 'proposal', 'supplier_proposal', 'order', 'supplier_order', 'contract', 'intervention', 'shipment', 'expensereport', 'project') as $element) {
	if (empty($docs[$element])) {
		$res = api('POST', '/emapiext/documents/build', $K, array('element' => $element, 'id' => 1));
		if ($res[0] === 400) {
			ok(true, 'build '.$element.' while its module is disabled → 400');
			skip('build '.$element, 'module not enabled on this instance');
		} elseif ($SHARED || in_array($element, array('shipment', 'supplier_proposal'), true)) {
			skip('build '.$element, 'no test object of this kind could be created on this instance');
		} else {
			ok(false, 'build '.$element.': no fixture');
		}
		continue;
	}
	$res = api('POST', '/emapiext/documents/build', $K, array('element' => $element, 'id' => $docs[$element]));
	if ($SHARED && $res[0] === 400 && strpos(msg($res), 'No document model available') !== false) {
		ok(true, 'build '.$element.' → 400 when the instance has no document model for it');
		skip('build '.$element, 'no document model enabled on this shared instance, and none is added');
		continue;
	}
	if (!expect(200, $res, 'build '.$element)) {
		continue;
	}
	$b = $res[1];
	if (!is_array($b) && trim($res[2]) === '' && $element === 'shipment') {
		// A test shipment has no order behind it; with some models the core ends the request
		// without an answer. Same call through the core route, to tell the two apart.
		$core = api('PUT', '/documents/builddoc', $K, array('modulepart' => 'expedition', 'original_file' => 'sending/(PROV'.$docs[$element].')/(PROV'.$docs[$element].').pdf', 'langcode' => 'en_US'));
		ok(trim($core[2]) === '', 'build shipment: empty answer, exactly like the core PUT /documents/builddoc for this shipment', 'core answered '.$core[0].' '.substr($core[2], 0, 200));
		info('build shipment on '.$VERSION.': 200 with an empty body, from emapiext and from the core PUT /documents/builddoc alike (shipment without order, model of the instance)');
		continue;
	}
	if (!ok(is_array($b), 'build '.$element.': the answer is JSON', $res[0].' '.substr($res[2], 0, 300))) {
		continue;
	}
	$built[$element] = $b;
	ok(keys($b) === array('element', 'id', 'modulepart', 'filename', 'relative_path', 'size', 'model', 'content_base64'), 'build '.$element.': documented shape', json_encode(array_keys($b)));
	ok($b['element'] === $element && $b['id'] === $docs[$element] && $b['size'] > 500 && $b['content_base64'] === null && $b['model'] !== '' && preg_match('/\.pdf$/i', $b['filename']), 'build '.$element.': a PDF was generated', json_encode($b));
	ok(strpos($b['relative_path'], '..') === false && $b['relative_path'][0] !== '/' && basename($b['relative_path']) === $b['filename'], 'build '.$element.': relative path is relative');
	$dl = api('GET', '/documents/download?modulepart='.rawurlencode($b['modulepart']).'&original_file='.rawurlencode($b['relative_path']), $K);
	ok($dl[0] === 200 && isset($dl[1]['content']) && strpos((string) base64_decode($dl[1]['content']), '%PDF') === 0, 'build '.$element.': the file is where the core serves it (GET /documents/download)', $dl[0].' '.msg($dl));
	$res = api('POST', '/emapiext/documents/build', $K, array('element' => $element, 'id' => $docs[$element], 'return_content' => 1, 'langcode' => 'en_US'));
	if (expect(200, $res, 'build '.$element.' with return_content and langcode')) {
		$bin = base64_decode((string) $res[1]['content_base64'], true);
		ok($bin !== false && strpos($bin, '%PDF') === 0 && strlen($bin) === $res[1]['size'], 'build '.$element.': content_base64 decodes to the PDF', strlen((string) $bin).' vs '.$res[1]['size']);
	}
}
if (!empty($docs['invoice'])) {
	$e = 'invoice';
	$id = $docs[$e];
	expect(400, api('POST', '/emapiext/documents/build', $K, array('element' => 'nope', 'id' => $id)), 'build: unknown element');
	expect(400, api('POST', '/emapiext/documents/build', $K, array('id' => $id)), 'build: element missing');
	expect(400, api('POST', '/emapiext/documents/build', $K, array('element' => $e)), 'build: id missing');
	expect(400, api('POST', '/emapiext/documents/build', $K, array('element' => $e, 'id' => 0)), 'build: id 0');
	expect(400, api('POST', '/emapiext/documents/build', $K, array('element' => $e, 'id' => -1)), 'build: id -1');
	expect(400, api('POST', '/emapiext/documents/build', $K, array('element' => $e, 'id' => 'abc')), 'build: id abc');
	expect(404, api('POST', '/emapiext/documents/build', $K, array('element' => $e, 'id' => 99999999)), 'build: unknown object');
	expect(400, api('POST', '/emapiext/documents/build', $K, array('element' => $e, 'id' => $id, 'model' => 'no_such_model_xyz')), 'build: model that is not enabled');
	expect(400, api('POST', '/emapiext/documents/build', $K, array('element' => $e, 'id' => $id, 'model' => '../../crabe')), 'build: model with a path');
	expect(400, api('POST', '/emapiext/documents/build', $K, array('element' => $e, 'id' => $id, 'model' => 'generic_invoice_odt:/etc/passwd')), 'build: ODT model path from the client');
	expect(400, api('POST', '/emapiext/documents/build', $K, array('element' => $e, 'id' => $id, 'langcode' => '../fr_FR')), 'build: bad langcode');
	expect(400, api('POST', '/emapiext/documents/build', $K, array('element' => $e, 'id' => $id, 'return_content' => 'yes')), 'build: bad return_content');
	if (!empty($built[$e])) {
		$res = api('POST', '/emapiext/documents/build', $K, array('element' => $e, 'id' => $id, 'model' => $built[$e]['model']));
		ok($res[0] === 200 && $res[1]['model'] === $built[$e]['model'], 'build: explicit model accepted', msg($res));
		tool('const EMAPIEXT_BUILD_MAX_CONTENT_SIZE 200');
		expect(413, api('POST', '/emapiext/documents/build', $K, array('element' => $e, 'id' => $id, 'return_content' => 1)), 'build: content larger than EMAPIEXT_BUILD_MAX_CONTENT_SIZE');
		$res = api('POST', '/emapiext/documents/build', $K, array('element' => $e, 'id' => $id));
		ok($res[0] === 200 && $res[1]['content_base64'] === null, 'build: the size limit only applies to return_content', msg($res));
		tool('const EMAPIEXT_BUILD_MAX_CONTENT_SIZE');
	}
}
$res = api('POST', '/emapiext/documents/build', $K, array('element' => 'thirdparty', 'id' => $socA));
ok($res[0] === 400 && strpos(msg($res), 'thirdparty') !== false, 'build thirdparty → 400 on every version', $res[0].' '.msg($res));
if ($ticketDoc) {
	$res = api('POST', '/emapiext/documents/build', $K, array('element' => 'ticket', 'id' => $ticketDoc));
	if ($MAJOR < 20) {
		ok($res[0] === 400 && strpos(msg($res), 'No document model available for element ticket on Dolibarr '.$VERSION) !== false, 'build ticket → 400 before Dolibarr 20', $res[0].' '.msg($res));
	} else {
		ok($res[0] === 200 || ($res[0] === 400 && strpos(msg($res), 'No document model available') !== false), 'build ticket on 20+: 200, or 400 when no ticket model is set', $res[0].' '.msg($res));
		info('build ticket on '.$VERSION.' answered '.$res[0].($res[0] === 200 ? ' ('.$res[1]['filename'].', model '.$res[1]['model'].')' : ': '.msg($res)));
	}
} else {
	skip('build ticket', 'ticket module not enabled on this instance');
}

section('Documents: attach');
$b64 = base64_encode($pdfBytes);
$web = weblogin($ADMIN['login'], $ADMIN['password']);
$tabs = array('supplier_invoice' => '/fourn/facture/document.php?id=', 'thirdparty' => '/societe/document.php?socid=', 'invoice' => '/compta/facture/document.php?id=', 'project' => '/projet/document.php?id=',
	'proposal' => '/comm/propal/document.php?id=', 'order' => '/commande/document.php?id=', 'supplier_order' => '/fourn/commande/document.php?id=', 'contract' => '/contrat/document.php?id=',
	'intervention' => '/fichinter/document.php?id=', 'expensereport' => '/expensereport/document.php?id=', 'ticket' => '/ticket/document.php?id=',
	'supplier_proposal' => '/supplier_proposal/document.php?id=', 'shipment' => '/expedition/document.php?id=');
$attachTargets = $docs;
$attachTargets['thirdparty'] = $socA;
if ($ticketDoc) {
	$attachTargets['ticket'] = $ticketDoc;
}
foreach ($attachTargets as $element => $id) {
	$name = $P.'-scan-'.$element.'.pdf';
	$res = api('POST', '/emapiext/documents/attach', $K, array('element' => $element, 'id' => $id, 'filename' => $name, 'content_base64' => $b64));
	if (!expect(200, $res, 'attach on '.$element)) {
		continue;
	}
	$a = $res[1];
	ok(keys($a) === array('element', 'id', 'modulepart', 'filename', 'relative_path', 'size'), 'attach '.$element.': documented shape', json_encode(array_keys($a)));
	ok($a['filename'] === $name && $a['size'] === strlen($pdfBytes) && basename($a['relative_path']) === $name && strpos($a['relative_path'], '..') === false, 'attach '.$element.': name and size', json_encode($a));
	$dl = api('GET', '/documents/download?modulepart='.rawurlencode($a['modulepart']).'&original_file='.rawurlencode($a['relative_path']), $K);
	ok($dl[0] === 200 && isset($dl[1]['content']) && base64_decode($dl[1]['content']) === $pdfBytes, 'attach '.$element.': the core serves the same bytes from the directory of the object', $dl[0].' '.msg($dl));
	if (!empty($built[$element])) {
		ok(dirname($built[$element]['relative_path']) === dirname($a['relative_path']), 'attach '.$element.': same directory as the PDF generated by the core', dirname($built[$element]['relative_path']).' vs '.dirname($a['relative_path']));
	}
	if (isset($tabs[$element])) {
		$page = web('GET', $tabs[$element].$id, $web);
		$perr = preg_match('/(?:Fatal error|Warning|Notice|Deprecated|Parse error)<\/b>:(.{0,220})|Uncaught (.{0,220})/s', $page[1], $pm) ? trim(strip_tags($pm[0])) : '';
		ok($page[0] === 200 && strpos($page[1], $name) !== false, 'attach '.$element.': the file is listed in the "Linked files" tab of the object', 'HTTP '.$page[0].', '.strlen($page[1]).' bytes');
		if ($perr !== '') {
			if (stripos($perr, 'emapiext') !== false) {
				ok(false, 'attach '.$element.': PHP error of emapiext in the tab', $perr);
			} else {
				info('the "Linked files" tab of '.$element.' shows a PHP message of the core on '.$VERSION.': '.preg_replace('/\s+/', ' ', $perr));
			}
		}
	}
}
if (!empty($attachTargets['supplier_invoice'])) {
	$ecm = tool('query ecm '.$attachTargets['supplier_invoice'].' facture_fourn');
	$n = 0;
	foreach ((array) $ecm['result'] as $row) {
		if ($row['filename'] === $P.'-scan-supplier_invoice.pdf') {
			$n++;
		}
	}
	// The same upload through the core API, to compare the indexing.
	$core = api('POST', '/documents/upload', $K, array('filename' => $P.'-core-upload.pdf', 'modulepart' => 'supplier_invoice', 'ref' => (string) (api('GET', '/supplierinvoices/'.$attachTargets['supplier_invoice'], $K)[1]['ref']), 'filecontent' => $b64, 'fileencoding' => 'base64', 'overwriteifexists' => 1));
	$ecm = tool('query ecm '.$attachTargets['supplier_invoice'].' facture_fourn');
	$nc = 0;
	foreach ((array) $ecm['result'] as $row) {
		if ($row['filename'] === $P.'-core-upload.pdf') {
			$nc++;
		}
	}
	info('llx_ecm_files: emapiext attach indexed '.$n.' row(s); the core POST /documents/upload ('.$core[0].') indexed '.$nc.' row(s) for the same object');
	ok($core[0] !== 200 || $n === $nc, 'attach: indexed in llx_ecm_files exactly as the core does on this version', $n.' vs '.$nc);
}

$t = !empty($attachTargets['invoice']) ? array('invoice', $attachTargets['invoice']) : array('thirdparty', $socA);
$base = array('element' => $t[0], 'id' => $t[1], 'content_base64' => $b64);
foreach (array('x.php', 'X.PHtml', '../a.pdf', 'a/b.pdf', 'a\\b.pdf', 'x.phar', '.htaccess', 'a.user.ini', 'x.PHP', 'x.php.', '..', '', '.hidden.pdf', 'a<b>.pdf') as $bad) {
	expect(400, api('POST', '/emapiext/documents/attach', $K, $base + array('filename' => $bad)), 'attach: filename '.json_encode($bad));
}
expect(400, api('POST', '/emapiext/documents/attach', $K, array('element' => $t[0], 'id' => $t[1], 'content_base64' => $b64)), 'attach: filename missing');
expect(400, api('POST', '/emapiext/documents/attach', $K, array('element' => $t[0], 'id' => $t[1], 'filename' => 'a.pdf')), 'attach: content missing');
expect(400, api('POST', '/emapiext/documents/attach', $K, array('element' => $t[0], 'id' => $t[1], 'filename' => 'a.pdf', 'content_base64' => 'not base64 !!')), 'attach: invalid base64');
expect(400, api('POST', '/emapiext/documents/attach', $K, array('element' => 'nope', 'id' => $t[1], 'filename' => 'a.pdf', 'content_base64' => $b64)), 'attach: unknown element');
expect(400, api('POST', '/emapiext/documents/attach', $K, array('element' => $t[0], 'id' => 0, 'filename' => 'a.pdf', 'content_base64' => $b64)), 'attach: id 0');
expect(400, api('POST', '/emapiext/documents/attach', $K, array('element' => $t[0], 'id' => 'abc', 'filename' => 'a.pdf', 'content_base64' => $b64)), 'attach: id abc');
expect(404, api('POST', '/emapiext/documents/attach', $K, array('element' => $t[0], 'id' => 99999999, 'filename' => 'a.pdf', 'content_base64' => $b64)), 'attach: unknown object');
expect(400, api('POST', '/emapiext/documents/attach', $K, $base + array('filename' => 'a.pdf', 'overwrite' => 'yes')), 'attach: bad overwrite');
// A path sent in extra fields is ignored: the file still lands in the directory of the object.
$res = api('POST', '/emapiext/documents/attach', $K, $base + array('filename' => $P.'-extra.pdf', 'subdir' => '../../..', 'path' => '/tmp', 'modulepart' => 'ecm', 'ref' => '../x'));
ok($res[0] === 200 && dirname($res[1]['relative_path']) === dirname(api('POST', '/emapiext/documents/attach', $K, $base + array('filename' => $P.'-extra2.pdf'))[1]['relative_path']), 'attach: path-like extra parameters are ignored', msg($res));

$name = $P.'-scan-'.$t[0].'.pdf';
expect(409, api('POST', '/emapiext/documents/attach', $K, $base + array('filename' => $name)), 'attach: existing file without overwrite');
$new = "%PDF-1.4\n% replaced\n%%EOF\n";
$res = api('POST', '/emapiext/documents/attach', $K, array('element' => $t[0], 'id' => $t[1], 'filename' => $name, 'content_base64' => base64_encode($new), 'overwrite' => 1));
if (expect(200, $res, 'attach: existing file with overwrite=1')) {
	$dl = api('GET', '/documents/download?modulepart='.rawurlencode($res[1]['modulepart']).'&original_file='.rawurlencode($res[1]['relative_path']), $K);
	ok($dl[0] === 200 && base64_decode($dl[1]['content']) === $new, 'attach overwrite: content replaced');
}
$res = api('POST', '/emapiext/documents/attach', $K, $base + array('filename' => $P.' été & co (1).pdf'));
ok($res[0] === 200 && strpos($res[1]['filename'], '/') === false && strpos($res[1]['filename'], $P) === 0, 'attach: a name with spaces and accents is cleaned by the core rule', $res[0].' '.json_encode(isset($res[1]['filename']) ? $res[1]['filename'] : msg($res)));
$res = api('POST', '/emapiext/documents/attach', $K, $base + array('filename' => $P.'-page.html'));
ok($res[0] === 200 && preg_match('/\.noexe$/', $res[1]['filename']), 'attach: a file with executable content gets the .noexe suffix of the core', $res[0].' '.json_encode(isset($res[1]['filename']) ? $res[1]['filename'] : msg($res)));

if ($SHARED) {
	skip('attach with MAIN_UPLOAD_DOC=0 (403) and over the size limit (413)', 'shared instance: the global upload setting is not touched');
} else {
	tool('const MAIN_UPLOAD_DOC 0');
	expect(403, api('POST', '/emapiext/documents/attach', $K, $base + array('filename' => $P.'-off.pdf')), 'attach: uploads disabled (MAIN_UPLOAD_DOC=0)');
	tool('const MAIN_UPLOAD_DOC 1');
	expect(413, api('POST', '/emapiext/documents/attach', $K, array_merge($base, array('filename' => $P.'-big.pdf', 'content_base64' => base64_encode(str_repeat('A', 2048))))), 'attach: larger than MAIN_UPLOAD_DOC');
	expect(200, api('POST', '/emapiext/documents/attach', $K, array_merge($base, array('filename' => $P.'-small.pdf', 'content_base64' => base64_encode(str_repeat('A', 1024))))), 'attach: exactly at the limit');
	tool('const MAIN_UPLOAD_DOC '.((int) $prep['upload_kb'] > 0 ? (int) $prep['upload_kb'] : 2048));
	expect(200, api('POST', '/emapiext/documents/attach', $K, $base + array('filename' => $P.'-on.pdf')), 'attach: works again once uploads are restored');
}

// ------------------------------------------------------------------ 4. leave

section('Leave');
if (!$has('HOLIDAY')) {
	expect(400, api('GET', '/emapiext/holidays/types', $K), 'holidays/types without the leave module');
	expect(400, api('GET', '/emapiext/holidays/balances', $K), 'holidays/balances without the leave module');
	skip('leave scenarios', 'leave module not enabled on this instance');
} else {
	$res = api('GET', '/emapiext/holidays/types', $K);
	$typeId = 0;
	if (expect(200, $res, 'holidays/types')) {
		ok(count($res[1]) >= 1, 'holidays/types: at least one type');
		$shape = true;
		foreach ($res[1] as $t1) {
			$shape = $shape && array_keys($t1) === array('id', 'code', 'label', 'affect', 'delay', 'new_by_month', 'active') && $t1['active'] === 1 && is_int($t1['id']);
			if ($t1['affect'] === 1 && !$typeId) {
				$typeId = $t1['id'];
			}
		}
		ok($shape, 'holidays/types: documented shape, active types only by default', json_encode(isset($res[1][0]) ? $res[1][0] : null));
	}
	$all = api('GET', '/emapiext/holidays/types?active=-1', $K);
	$inactive = api('GET', '/emapiext/holidays/types?active=0', $K);
	ok($all[0] === 200 && $inactive[0] === 200 && count($all[1]) === count($res[1]) + count($inactive[1]), 'holidays/types: active=-1 is active + inactive', count((array) $all[1]).' = '.count((array) $res[1]).' + '.count((array) $inactive[1]));
	expect(400, api('GET', '/emapiext/holidays/types?active=5', $K), 'holidays/types: bad active');
	expect(403, api('GET', '/emapiext/holidays/types', $KS), 'holidays/types without holiday/read');

	if (!$typeId && $all[0] === 200) {
		// No active type holds a balance for the country of the company: balances are also
		// reported for the inactive types, take one of those.
		foreach ($all[1] as $t1) {
			if ($t1['affect'] === 1) {
				$typeId = $t1['id'];
				break;
			}
		}
	}
	if (!$typeId) {
		skip('balances', 'no leave type holds a balance');
	} else {
		tool('balance '.$users['limited']['id'].' '.$typeId.' 12.5');
		tool('balance '.$users['sub']['id'].' '.$typeId.' 3');
		tool('balance '.$ADMIN['id'].' '.$typeId.' 7');
		$res = api('GET', '/emapiext/holidays/balances?user_id='.$users['limited']['id'].'&type_id='.$typeId, $KL);
		ok($res[0] === 200 && count($res[1]) === 1 && $res[1][0] === array('user_id' => (int) $users['limited']['id'], 'type_id' => $typeId, 'type_code' => $res[1][0]['type_code'], 'balance' => 12.5), 'balances: one\'s own', $res[0].' '.json_encode($res[1]));
		$res = api('GET', '/emapiext/holidays/balances?user_id='.$users['sub']['id'].'&type_id='.$typeId, $KL);
		ok($res[0] === 200 && count($res[1]) === 1 && $res[1][0]['balance'] == 3, 'balances: of a subordinate', $res[0].' '.json_encode($res[1]));
		expect(403, api('GET', '/emapiext/holidays/balances?user_id='.$ADMIN['id'], $KL), 'balances: of another user without readall');
		$res = api('GET', '/emapiext/holidays/balances?type_id='.$typeId, $KL);
		$seen = array();
		foreach ((array) $res[1] as $b1) {
			$seen[] = $b1['user_id'];
		}
		sort($seen);
		$expSeen = array((int) $users['limited']['id'], (int) $users['sub']['id']);
		sort($expSeen);
		ok($res[0] === 200 && $seen === $expSeen, 'balances without user_id and without readall: oneself and subordinates only', json_encode($seen));
		$res = api('GET', '/emapiext/holidays/balances?type_id='.$typeId, $K);
		$seen = array();
		foreach ((array) $res[1] as $b1) {
			$seen[$b1['user_id']] = $b1['balance'];
		}
		ok($res[0] === 200 && isset($seen[$ADMIN['id']], $seen[$users['limited']['id']], $seen[$users['sub']['id']]) && $seen[$ADMIN['id']] == 7, 'balances with readall: every user', json_encode(array_keys($seen)));
		$res = api('GET', '/emapiext/holidays/balances?user_id='.$users['limited']['id'], $K);
		$affects = true;
		foreach ((array) $res[1] as $b1) {
			$affects = $affects && array_keys($b1) === array('user_id', 'type_id', 'type_code', 'balance');
		}
		ok($res[0] === 200 && count($res[1]) >= 1 && $affects, 'balances: one row per type that holds a balance');
		expect(400, api('GET', '/emapiext/holidays/balances?type_id=99999999', $K), 'balances: unknown type');
		expect(400, api('GET', '/emapiext/holidays/balances?user_id=99999999', $K), 'balances: unknown user');
		expect(400, api('GET', '/emapiext/holidays/balances?user_id=abc', $K), 'balances: user_id abc');
		expect(400, api('GET', '/emapiext/holidays/balances?user_id=0', $K), 'balances: user_id 0');
		expect(403, api('GET', '/emapiext/holidays/balances', $KS), 'balances without holiday/read');
		expect(403, api('GET', '/emapiext/holidays/balances', $KE), 'balances with an external user');
	}
}

// ------------------------------------------------------------------ 5. signature

section('User signature');
$html = '<p>Regards, <a href="https://www.e-dem.com">E-dem</a><script>alert(1)</script> <b onclick="x()">team</b></p>';
$uid = (int) $users['limited']['id'];
if (!$registry->isActive('users.signature')) {
	$res = api('PUT', '/emapiext/users/'.$uid.'/signature', $K, array('signature' => $html));
	ok($res[0] === 501 && strpos(msg($res), 'use PUT /users/{id}') !== false, 'users.signature → 501 pointing at the core on '.$VERSION, $res[0].' '.msg($res));
	$res = api('PUT', '/users/'.$uid, $K, array('signature' => $html));
	$g = api('GET', '/users/'.$uid, $K);
	info('core PUT /users/{id} on '.$VERSION.' stored the signature as: '.json_encode(isset($g[1]['signature']) ? $g[1]['signature'] : null));
	ok($g[0] === 200 && strpos((string) $g[1]['signature'], '<a href="https://www.e-dem.com"') !== false, 'on '.$VERSION.' the core keeps the HTML of the signature (the fix is not needed)');
	tool('const '.EmapiextRegistry::constName('users.signature').' on');
	$res = api('PUT', '/emapiext/users/'.$uid.'/signature', $K, array('signature' => $html));
	ok($res[0] === 200 && strpos($res[1]['signature'], '<script') === false && strpos($res[1]['signature'], '<a href="https://www.e-dem.com"') !== false, 'users.signature forced on: works and removes the script', $res[0].' '.msg($res));
	tool('const '.EmapiextRegistry::constName('users.signature'));
	expect(501, api('PUT', '/emapiext/users/'.$uid.'/signature', $K, array('signature' => $html)), 'users.signature back to 501 once the forcing is removed');
} else {
	api('PUT', '/users/'.$uid, $K, array('signature' => $html));
	$g = api('GET', '/users/'.$uid, $K);
	$coreSig = isset($g[1]['signature']) ? (string) $g[1]['signature'] : '';
	info('core PUT /users/{id} on '.$VERSION.' stored the signature as: '.json_encode($coreSig));
	ok(strpos($coreSig, '<a') === false, 'on '.$VERSION.' the core strips the HTML of the signature (the fix is needed)', $coreSig);

	$res = api('PUT', '/emapiext/users/'.$uid.'/signature', $K, array('signature' => $html));
	if (expect(200, $res, 'users.signature')) {
		$sig = $res[1]['signature'];
		ok($res[1]['id'] === $uid && strpos($sig, '<a href="https://www.e-dem.com">E-dem</a>') !== false, 'signature: the link is kept', $sig);
		ok(stripos($sig, '<script') === false && stripos($sig, 'alert(1)') === false || stripos($sig, '<script') === false, 'signature: the script tag is removed', $sig);
		ok(stripos($sig, 'onclick') === false, 'signature: the event handler is removed', $sig);
		$g = api('GET', '/users/'.$uid, $K);
		ok($g[0] === 200 && $g[1]['signature'] === $sig, 'signature: read back through the core GET /users/{id}');
	}
	$res = api('PUT', '/emapiext/users/'.$uid.'/signature', $K, array('signature' => ''));
	ok($res[0] === 200 && $res[1]['signature'] === '', 'signature: an empty string clears it', msg($res));
	expect(400, api('PUT', '/emapiext/users/'.$uid.'/signature', $K, array()), 'signature: missing');
	expect(400, api('PUT', '/emapiext/users/'.$uid.'/signature', $K, array('signature' => array('a'))), 'signature: not a string');
	expect(404, api('PUT', '/emapiext/users/99999999/signature', $K, array('signature' => 'x')), 'signature: unknown user');
	expect(403, api('PUT', '/emapiext/users/'.$users['sub']['id'].'/signature', $KL, array('signature' => 'x')), 'signature: another user without user/user/creer');
	expect(403, api('PUT', '/emapiext/users/'.$uid.'/signature', $KL, array('signature' => 'x')), 'signature: oneself without user/self/creer');
	expect(403, api('PUT', '/emapiext/users/'.$ADMIN['id'].'/signature', $KL, array('signature' => 'x')), 'signature: an administrator by a non-administrator');
	$g = api('GET', '/users/'.$uid, $K);
	ok(isset($g[1]) && is_array($g[1]) && (string) (isset($g[1]['signature']) ? $g[1]['signature'] : '') === '', 'refused signatures changed nothing');
	foreach (array('0', '-1', 'abc') as $bad) {
		expect(400, api('PUT', '/emapiext/users/'.$bad.'/signature', $K, array('signature' => 'x')), 'signature: id '.$bad);
	}
}

// ------------------------------------------------------------------ 6. ticket deletion

section('Ticket deletion');
if (!$has('TICKET')) {
	if ($registry->isActive('tickets.delete')) {
		expect(400, api('DELETE', '/emapiext/tickets/1', $K), 'tickets.delete without the ticket module');
	} else {
		expect(501, api('DELETE', '/emapiext/tickets/1', $K), 'tickets.delete → 501');
	}
	skip('ticket deletion', 'ticket module not enabled on this instance');
} else {
	$mk = function ($n) use ($K, $P, $socA) {
		return create('/tickets', $K, array('subject' => $P.' ticket '.$n, 'message' => $P.' message', 'fk_soc' => $socA, 'type_code' => 'OTHER', 'severity_code' => 'NORMAL'), 'ticket '.$n);
	};
	$t1 = $mk(1);
	$t2 = $mk(2);
	if (!$registry->isActive('tickets.delete')) {
		$res = api('DELETE', '/emapiext/tickets/'.$t1, $K);
		ok($res[0] === 501 && strpos(msg($res), 'use DELETE /tickets/{id}') !== false, 'tickets.delete → 501 pointing at the core on '.$VERSION, $res[0].' '.msg($res));
		ok(tool('query ticket '.$t1)['result'] === 1, '501: the ticket is still there');
		$res = api('DELETE', '/tickets/'.$t1, $K);
		ok($res[0] === 200 && tool('query ticket '.$t1)['result'] === 0, 'on '.$VERSION.' the core DELETE /tickets/{id} works (the fix is not needed)', $res[0].' '.msg($res));
		tool('const '.EmapiextRegistry::constName('tickets.delete').' on');
		$res = api('DELETE', '/emapiext/tickets/'.$t2, $K);
		ok($res[0] === 200 && tool('query ticket '.$t2)['result'] === 0, 'tickets.delete forced on: works', $res[0].' '.msg($res));
		tool('const '.EmapiextRegistry::constName('tickets.delete'));
		expect(501, api('DELETE', '/emapiext/tickets/'.$t2, $K), 'tickets.delete back to 501 once the forcing is removed');
	} else {
		$res = api('DELETE', '/tickets/'.$t1, $K);
		$still = tool('query ticket '.$t1)['result'];
		info('core DELETE /tickets/{id} on '.$VERSION.' answered '.$res[0].' ('.substr(msg($res), 0, 120).'); ticket still present: '.($still ? 'yes' : 'no'));
		ok($res[0] !== 200 || $still === 1, 'on '.$VERSION.' the core DELETE /tickets/{id} fails (the fix is needed)', $res[0].' still='.$still);
		if ($still !== 1) {
			$t1 = $mk('1bis');
		}
		expect(403, api('DELETE', '/emapiext/tickets/'.$t1, $KL), 'tickets.delete without ticket/delete');
		$res = api('DELETE', '/emapiext/tickets/'.$t1, $K);
		ok($res[0] === 200 && $res[1] === array('success' => array('code' => 200, 'message' => 'Ticket deleted')), 'tickets.delete', $res[0].' '.msg($res));
		ok(tool('query ticket '.$t1)['result'] === 0, 'tickets.delete: the ticket is gone');
		expect(404, api('DELETE', '/emapiext/tickets/'.$t1, $K), 'tickets.delete: already deleted');
		expect(404, api('DELETE', '/emapiext/tickets/99999999', $K), 'tickets.delete: unknown ticket');
		foreach (array('0', '-1', 'abc') as $bad) {
			expect(400, api('DELETE', '/emapiext/tickets/'.$bad, $K), 'tickets.delete: id '.$bad);
		}
		// A ticket with an attached file: its directory goes with it.
		api('POST', '/emapiext/documents/attach', $K, array('element' => 'ticket', 'id' => $t2, 'filename' => $P.'-ticket.pdf', 'content_base64' => $b64));
		$res = api('DELETE', '/emapiext/tickets/'.$t2, $K);
		ok($res[0] === 200 && tool('query ticket '.$t2)['result'] === 0, 'tickets.delete: a ticket with an attached file', $res[0].' '.msg($res));
	}
}

// ------------------------------------------------------------------ 7. rights

section('Rights: limited user (read only) on every write');
if ($has('PROJET')) {
	expect(403, api('POST', '/emapiext/timespent', $KL, array('task_id' => $taskA, 'date' => '2026-11-04', 'duration' => 60)), 'limited: create time spent');
	expect(403, api('PUT', '/emapiext/timespent/'.$lines['a'], $KL, array('duration' => 60)), 'limited: update time spent');
	expect(403, api('POST', '/emapiext/timespent/'.$lines['a'].'/setinvoiced', $KL, array('invoice_id' => $invD[0])), 'limited: setinvoiced');
	expect(403, api('POST', '/emapiext/timespent/'.$lines['a'].'/setnotinvoiced', $KL), 'limited: setnotinvoiced');
	expect(403, api('POST', '/emapiext/timespent/setinvoiced', $KL, array('ids' => array($lines['a']), 'invoice_id' => $invD[0])), 'limited: batch setinvoiced');
	expect(403, api('POST', '/emapiext/timespent/setnotinvoiced', $KL, array('ids' => array($lines['a']))), 'limited: batch setnotinvoiced');
	$res = api('GET', '/emapiext/timespent/'.$lines['a'], $KL);
	ok($res[0] === 200 && $res[1]['duration'] === 3600 && $res[1]['invoice_id'] === null, 'limited: reading is allowed and nothing was written', $res[0].' '.msg($res));
	expect(200, api('GET', '/emapiext/timespent?task_id='.$taskA, $KL), 'limited: list is allowed');
	expect(403, api('GET', '/emapiext/timespent', $KS), 'user without right: list');
	expect(403, api('GET', '/emapiext/timespent/'.$lines['a'], $KS), 'user without right: get');
}
foreach ($attachTargets as $element => $id) {
	expect(403, api('POST', '/emapiext/documents/attach', $KL, array('element' => $element, 'id' => $id, 'filename' => $P.'-limited.pdf', 'content_base64' => $b64)), 'limited: attach on '.$element);
	if ($element !== 'thirdparty' && $element !== 'ticket') {
		expect(403, api('POST', '/emapiext/documents/build', $KL, array('element' => $element, 'id' => $id)), 'limited: build '.$element);
	}
}

section('Rights: external user of third party A on objects of third party B');
if ($has('PROJET')) {
	expect(200, api('GET', '/emapiext/timespent/'.$lines['a'], $KE), 'external: line of a project of its own third party');
	expect(403, api('GET', '/emapiext/timespent/'.$lines['B'], $KE), 'external: line of a project of another third party');
	expect(403, api('GET', '/emapiext/timespent/'.$lines['z'], $KE), 'external: line of a project without third party');
	expect(403, api('GET', '/emapiext/timespent?project_id='.$projB, $KE), 'external: list of a project of another third party');
	$res = api('GET', '/emapiext/timespent?limit=500', $KE);
	$mine = $res[0] === 200 && count($res[1]) >= 1;
	foreach ((array) $res[1] as $l) {
		$mine = $mine && $l['thirdparty_id'] === $socA;
	}
	ok($mine, 'external: the list only holds lines of projects of its third party', $res[0].' '.count((array) $res[1]).' line(s)');
	expect(403, api('PUT', '/emapiext/timespent/'.$lines['B'], $KE, array('duration' => 60)), 'external: update a line of another third party');
	expect(403, api('POST', '/emapiext/timespent/'.$lines['B'].'/setnotinvoiced', $KE), 'external: setnotinvoiced on another third party');
	if ($has('FACTURE')) {
		expect(403, api('POST', '/emapiext/timespent/'.$lines['c'].'/setinvoiced', $KE, array('invoice_id' => $invB[0], 'force' => 1)), 'external: link to an invoice of another third party, even with force');
		expect(403, api('POST', '/emapiext/timespent/setinvoiced', $KE, array('ids' => array($lines['c'], $lines['B']), 'invoice_id' => $invD[0], 'force' => 1)), 'external: batch holding a line of another third party');
		$g = api('GET', '/emapiext/timespent/'.$lines['c'], $K);
		ok($g[1]['invoice_id'] === null, 'external refusals changed nothing');
	}
}
if ($has('FACTURE')) {
	expect(403, api('POST', '/emapiext/documents/build', $KE, array('element' => 'invoice', 'id' => $invB[0])), 'external: build the invoice of another third party');
	expect(403, api('POST', '/emapiext/documents/attach', $KE, array('element' => 'invoice', 'id' => $invB[0], 'filename' => $P.'-ext.pdf', 'content_base64' => $b64)), 'external: attach on the invoice of another third party');
	expect(200, api('POST', '/emapiext/documents/attach', $KE, array('element' => 'invoice', 'id' => $invD[0], 'filename' => $P.'-ext-own.pdf', 'content_base64' => $b64)), 'external: attach on an invoice of its own third party');
}
expect(403, api('POST', '/emapiext/documents/attach', $KE, array('element' => 'thirdparty', 'id' => $socB, 'filename' => $P.'-ext.pdf', 'content_base64' => $b64)), 'external: attach on another third party');
if ($projA && $projB) {
	// The core lets an external user write on the public project of any third party; emapiext does not.
	expect(403, api('POST', '/emapiext/documents/attach', $KE, array('element' => 'project', 'id' => $projB, 'filename' => $P.'-ext-proj.pdf', 'content_base64' => $b64)), 'external: attach on the project of another third party');
	expect(403, api('POST', '/emapiext/documents/build', $KE, array('element' => 'project', 'id' => $projB, 'return_content' => 1)), 'external: build the project of another third party');
	expect(403, api('POST', '/emapiext/documents/attach', $KE, array('element' => 'project', 'id' => $proj0, 'filename' => $P.'-ext-proj.pdf', 'content_base64' => $b64)), 'external: attach on a project without third party');
	expect(200, api('POST', '/emapiext/documents/attach', $KE, array('element' => 'project', 'id' => $projA, 'filename' => $P.'-ext-proj-own.pdf', 'content_base64' => $b64)), 'external: attach on a project of its own third party');
}
// The core never grants societe/creer to an external user (User::hasRight), so even its own third party is refused.
$res = api('POST', '/emapiext/documents/attach', $KE, array('element' => 'thirdparty', 'id' => $socA, 'filename' => $P.'-ext-own.pdf', 'content_base64' => $b64));
ok($res[0] === 403 || $res[0] === 200, 'external: attach on its own third party follows the right given by the core', $res[0].' '.msg($res));
info('external user attaching on its own third party: '.$res[0].($res[0] === 403 ? ' (the core denies societe/creer to external users)' : ''));
if ($has('TICKET') && $registry->isActive('tickets.delete')) {
	$tb = create('/tickets', $K, array('subject' => $P.' ticket B', 'message' => $P, 'fk_soc' => $socB, 'type_code' => 'OTHER', 'severity_code' => 'NORMAL'), 'ticket of B');
	expect(403, api('DELETE', '/emapiext/tickets/'.$tb, $KE), 'external: delete the ticket of another third party');
	ok(tool('query ticket '.$tb)['result'] === 1, 'external refusal: the ticket is still there');
}

// ------------------------------------------------------------------ 8. ids

section('Ids 0, -1 and abc on every route with an id');
foreach (array('0', '-1', 'abc', '1.5') as $bad) {
	if ($has('PROJET')) {
		expect(400, api('GET', '/emapiext/timespent/'.$bad, $K), 'GET timespent/'.$bad);
		expect(400, api('PUT', '/emapiext/timespent/'.$bad, $K, array('duration' => 60)), 'PUT timespent/'.$bad);
		expect(400, api('POST', '/emapiext/timespent/'.$bad.'/setinvoiced', $K, array('invoice_id' => 1)), 'POST timespent/'.$bad.'/setinvoiced');
		expect(400, api('POST', '/emapiext/timespent/'.$bad.'/setnotinvoiced', $K), 'POST timespent/'.$bad.'/setnotinvoiced');
	}
	expect($registry->isActive('users.signature') ? 400 : 501, api('PUT', '/emapiext/users/'.$bad.'/signature', $K, array('signature' => 'x')), 'PUT users/'.$bad.'/signature');
	expect($registry->isActive('tickets.delete') ? 400 : 501, api('DELETE', '/emapiext/tickets/'.$bad, $K), 'DELETE tickets/'.$bad);
}

// ------------------------------------------------------------------ 9. forcing, setup page, explorer

section('Setup page and forcing');
$page = web('GET', '/custom/emapiext/admin/setup.php', $web);
$okPage = $page[0] === 200 && !phpErrorsIn($page[1]);
foreach (EmapiextRegistry::keys() as $key) {
	$okPage = $okPage && strpos($page[1], '>'.$key.'<') !== false;
}
ok($okPage, 'setup page: loads without PHP error and lists the 15 endpoints', 'HTTP '.$page[0]);
ok(substr_count($page[1], '<select class="flat minwidth100" name="mode_') === 14, 'setup page: one selector per endpoint except status', (string) substr_count($page[1], 'name="mode_'));
ok(substr_count($page[1], '(501)') === 15 - count(array_filter($registry->all(), function ($s) {
	return $s['active'];
})), 'setup page: inactive endpoints are shown as 501');
$about = web('GET', '/custom/emapiext/admin/about.php', $web);
ok($about[0] === 200 && strpos($about[1], 'emAPI Extended '.EmapiextRegistry::MODULE_VERSION) !== false && !phpErrorsIn($about[1]), 'about page loads');
// No "mode" parameter: it would be saved as the display preference of the instance.
$mods = web('GET', '/admin/modules.php?search_keyword=emapi', $web);
ok($mods[0] === 200 && !phpErrorsIn($mods[1]) && stripos($mods[1], 'emAPI Extended') !== false, 'module list page shows the module without PHP error');

$token = preg_match('/name="token" value="([^"]+)"/', $page[1], $m) ? $m[1] : '';
$post = array('token' => $token, 'action' => 'update');
foreach (EmapiextRegistry::keys() as $key) {
	$post['mode_'.str_replace('.', '_', $key)] = 'auto';
}
$post['mode_holidays_types'] = 'off';
$page2 = web('POST', '/custom/emapiext/admin/setup.php', $web, $post);
ok($page2[0] === 200 && !phpErrorsIn($page2[1]), 'setup page: saving a forcing');
$res = api('GET', '/emapiext/holidays/types', $K);
ok($res[0] === 501 && strpos(msg($res), 'Disabled by administrator') !== false, 'forced off from the setup page: 501 Disabled by administrator', $res[0].' '.msg($res));
$st = api('GET', '/emapiext/status', $K);
$mode = '';
foreach ((array) $st[1]['endpoints'] as $e) {
	if ($e['key'] === 'holidays.types') {
		$mode = $e['mode'].'/'.($e['active'] ? 'active' : 'inactive');
	}
}
ok($mode === 'off/inactive', 'status reports the forced endpoint as off', $mode);
$post['mode_holidays_types'] = 'auto';
$token = preg_match('/name="token" value="([^"]+)"/', $page2[1], $m) ? $m[1] : $token;
$post['token'] = $token;
web('POST', '/custom/emapiext/admin/setup.php', $web, $post);
$res = api('GET', '/emapiext/holidays/types', $K);
ok($res[0] === ($has('HOLIDAY') ? 200 : 400), 'back to automatic from the setup page: the endpoint answers again', $res[0].' '.msg($res));
$st = api('GET', '/emapiext/status', $K);
$allAuto = true;
foreach ((array) $st[1]['endpoints'] as $e) {
	$allAuto = $allAuto && $e['mode'] === 'auto';
}
ok($allAuto, 'every endpoint is back in auto mode');
$nonadmin = weblogin('nobody-'.$now, 'x');
$page = web('GET', '/custom/emapiext/admin/setup.php', $nonadmin);
ok(strpos($page[1], 'name="mode_') === false, 'setup page is not shown without a session');
@unlink($nonadmin);

section('API explorer');
$sw = api('GET', '/explorer/swagger.json', $K);
$routes = array();
if ($sw[0] === 200 && isset($sw[1]['paths'])) {
	foreach ($sw[1]['paths'] as $path => $methods) {
		if (strpos($path, '/emapiext') === 0) {
			foreach (array_keys($methods) as $method) {
				$routes[] = strtoupper($method).' '.$path;
			}
		}
	}
}
$expRoutes = array();
foreach (EmapiextRegistry::definitions() as $def) {
	$expRoutes[] = $def['method'].' '.$def['url'];
}
sort($routes);
sort($expRoutes);
ok($routes === $expRoutes, 'explorer: the 15 routes are published', count($routes).' route(s): '.json_encode(array_values(array_diff($expRoutes, $routes))));

// ------------------------------------------------------------------ cleanup

section('Cleanup');
@unlink($web);
if (!$SHARED && !$NOVALIDATE && $has('FACTURE')) {
	foreach (array($invV[0], $invPaid[0]) as $id) {
		if ($id) {
			api('POST', '/invoices/'.$id.'/settodraft', $K, array('idwarehouse' => -1));
		}
	}
}
$clean = tool('cleanup'.(isset($opt['keep-module']) ? ' --keep-module' : ''));
$CLEANED = true;
if ($clean) {
	echo "  ".count($clean['actions'])." cleanup action(s); left: ".json_encode($clean['left'])."\n";
	foreach ($clean['actions'] as $a) {
		if (preg_match('/: (-\d+|0)$/', $a) || strpos($a, 'left enabled') !== false) {
			echo "  cleanup note: ".$a."\n";
		}
	}
	ok($clean['left']['societe'] === 0 && $clean['left']['user'] === 0 && $clean['left']['projet'] === 0 && $clean['left']['product'] === 0, 'cleanup: no TEST-APIEXT data left', json_encode($clean['left']));
	ok($clean['left']['const EMAPIEXT%'] === 0, 'cleanup: no EMAPIEXT constant left');
	ok($clean['left']['ecm_files'] === 0, 'cleanup: no index row of a test file left');
} else {
	ok(false, 'cleanup failed');
}

echo "\n";
foreach ($R['info'] as $i) {
	echo "INFO ".$i."\n";
}
echo "RESULT ".$VERSION.": ".$R['pass']." passed, ".$R['fail']." failed, ".$R['skip']." skipped, ".$R['phperrors']." PHP error(s) in answers\n";
exit(($R['fail'] || $R['phperrors']) ? 1 : 0);
