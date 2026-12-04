<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 * GPL v3 or later.
 *
 * Unit tests of the pure classes: no Dolibarr, no dependency. Run with: php tests/unit/run.php
 * (make test runs them under PHP 7.4 in Docker and under the local PHP).
 */

error_reporting(E_ALL);
set_error_handler(function ($no, $str, $file, $line) {
	throw new ErrorException($str, 0, $no, $file, $line);
});

$ROOT = dirname(dirname(__DIR__));
require_once $ROOT.'/class/emapiextexception.class.php';
require_once $ROOT.'/class/emapiextvalidator.class.php';
require_once $ROOT.'/class/emapiextregistry.class.php';
require_once $ROOT.'/class/emapiextdocuments.class.php';

$GLOBALS['T'] = array('pass' => 0, 'fail' => 0, 'current' => '');

function t_ok($cond, $label)
{
	if ($cond) {
		$GLOBALS['T']['pass']++;
	} else {
		$GLOBALS['T']['fail']++;
		echo "FAIL [".$GLOBALS['T']['current']."] ".$label."\n";
	}
}

function t_eq($expected, $actual, $label)
{
	t_ok($expected === $actual, $label.' — expected '.var_export($expected, true).', got '.var_export($actual, true));
}

/** The callback must raise an EmapiextException with this HTTP code. */
function t_throws($code, $callback, $label)
{
	try {
		$callback();
		t_ok(false, $label.' — no exception, expected '.$code);
	} catch (EmapiextException $e) {
		t_eq($code, $e->getHttpCode(), $label);
	}
}

function t_group($name)
{
	$GLOBALS['T']['current'] = $name;
}

// ---------------------------------------------------------------- registry

t_group('registry: versions');
t_eq('25.0.0', EmapiextRegistry::normalizeVersion('25.0.0-beta'), 'suffix removed');
t_eq('23.0.2', EmapiextRegistry::normalizeVersion('23.0.2'), 'plain version');
t_eq('18.0.0', EmapiextRegistry::normalizeVersion('18.0'), 'missing patch');
t_eq('24.0.0', EmapiextRegistry::normalizeVersion('24.0.0-rc2'), 'rc suffix');
t_eq('0.0.0', EmapiextRegistry::normalizeVersion('develop'), 'not a version');
t_eq(-1, EmapiextRegistry::compareVersions('19.0.4', '20.0.0'), '19.0.4 < 20.0.0');
t_eq(1, EmapiextRegistry::compareVersions('20.0.10', '20.0.9'), 'numeric, not alphabetical');
t_eq(0, EmapiextRegistry::compareVersions('25.0.0-beta', '25.0.0'), 'beta counts as the release');
t_eq(1, EmapiextRegistry::compareVersions('100.0.0', '25.0.0'), 'three digits major');

t_group('registry: matrix of the specification');
// A = active. Reference table, section 4 of the specification.
$versions = array('18.0.8', '19.0.4', '20.0.4', '21.0.1', '22.0.4', '23.0.2', '24.0.0', '25.0.0', '25.0.0-beta', '24.0.4', '23.0.4', '24.0.0-beta');
$always = array('status', 'timespent.list', 'timespent.get', 'timespent.create', 'timespent.update', 'timespent.setinvoiced', 'timespent.setnotinvoiced',
	'timespent.setinvoiced.batch', 'timespent.setnotinvoiced.batch', 'documents.build', 'documents.attach', 'holidays.types', 'holidays.balances');
$expected = array();
foreach ($versions as $v) {
	foreach ($always as $key) {
		$expected[$v][$key] = true;
	}
	$major = (int) $v;
	$expected[$v]['users.signature'] = ($major >= 20);
	$expected[$v]['tickets.delete'] = ($major >= 20 && $major < 25);
}
t_eq(15, count(EmapiextRegistry::keys()), '15 endpoints');
foreach ($versions as $v) {
	$registry = new EmapiextRegistry($v);
	t_eq(15, count($registry->all()), 'all() lists 15 endpoints on '.$v);
	foreach ($expected[$v] as $key => $active) {
		t_eq($active, $registry->isActive($key), $key.' on '.$v);
	}
}
foreach (EmapiextRegistry::definitions() as $key => $def) {
	t_ok(in_array($def['method'], array('GET', 'POST', 'PUT', 'DELETE'), true), $key.' has an HTTP method');
	t_ok(strpos($def['url'], '/emapiext/') === 0, $key.' is under /emapiext/');
	t_ok(($def['kind'] === 'addition') === ($def['core_endpoint'] === null), $key.': core_endpoint is null for an addition only');
}

t_group('registry: 501 messages');
$r = new EmapiextRegistry('25.0.0-beta');
t_throws(501, function () use ($r) {
	$r->assertActive('tickets.delete');
}, 'tickets.delete refused on 25');
$state = $r->evaluate('tickets.delete');
t_eq('Not exposed on Dolibarr 25.0.0: fixed in core, use DELETE /tickets/{id}', $r->inactiveMessage($state), 'message names the core endpoint');
$r = new EmapiextRegistry('19.0.4');
t_eq('Not exposed on Dolibarr 19.0.4: not needed before 20.0.0, use DELETE /tickets/{id}', $r->inactiveMessage($r->evaluate('tickets.delete')), 'message before the bug appeared');
$r = new EmapiextRegistry('18.0.8');
$state = $r->evaluate('users.signature');
t_eq(false, $state['active'], 'users.signature inactive on 18');
t_ok(strpos($r->inactiveMessage($state), 'use PUT /users/{id}') !== false, 'message sends to PUT /users/{id}');
t_eq('auto', $state['mode'], 'mode auto by default');
$r = new EmapiextRegistry('23.0.2');
$r->assertActive('tickets.delete');
t_ok(true, 'assertActive passes on an active endpoint');
t_throws(500, function () use ($r) {
	$r->evaluate('nope');
}, 'unknown key');

t_group('registry: forcing');
t_eq('EMAPIEXT_ENDPOINT_TIMESPENT_SETINVOICED_BATCH', EmapiextRegistry::constName('timespent.setinvoiced.batch'), 'constant name');
$r = new EmapiextRegistry('25.0.0', array('tickets.delete' => 'on', 'timespent.list' => 'off', 'documents.build' => '', 'holidays.types' => 'whatever', 'status' => 'off'));
$state = $r->evaluate('tickets.delete');
t_eq(true, $state['active'], 'forced on');
t_eq('on', $state['mode'], 'mode on');
$state = $r->evaluate('timespent.list');
t_eq(false, $state['active'], 'forced off');
t_eq('off', $state['mode'], 'mode off');
t_eq('Disabled by administrator', $r->inactiveMessage($state), '501 message when forced off');
t_eq('auto', $r->evaluate('documents.build')['mode'], 'empty value = auto');
t_eq('auto', $r->evaluate('holidays.types')['mode'], 'unknown value = auto');
t_eq(true, $r->isActive('holidays.types'), 'unknown value keeps the automatic state');
t_eq(true, $r->isActive('status'), 'status cannot be disabled');
$r = new EmapiextRegistry('23.0.2', array('tickets.delete' => 'OFF'));
t_eq(false, $r->isActive('tickets.delete'), 'value is case-insensitive');

t_group('registry: fixed_in per branch');
$defs = array('x.fix' => array('method' => 'DELETE', 'url' => '/emapiext/x/{id}', 'kind' => 'fix', 'core_endpoint' => 'DELETE /x/{id}',
	'broken_from' => '20.0.0', 'fixed_in' => array('23.0' => '23.0.5', '24.0' => '24.0.2', '25.0' => '25.0.0')));
$cases = array('19.0.4' => false, '20.0.0' => true, '22.0.4' => true, '23.0.4' => true, '23.0.5' => false, '23.0.6' => false,
	'24.0.1' => true, '24.0.2' => false, '24.0.4' => false, '25.0.0-beta' => false, '26.0.0' => false);
foreach ($cases as $v => $active) {
	$r = new EmapiextRegistry($v, array(), null, $defs);
	t_eq($active, $r->isActive('x.fix'), 'fix with back-ported corrections on '.$v);
}
$r = new EmapiextRegistry('19.0.4', array(), null, $defs);
t_ok(strpos($r->evaluate('x.fix')['reason'], 'not needed before 20.0.0') === 0, 'reason before the bug appeared');
$r = new EmapiextRegistry('23.0.4', array(), null, $defs);
t_ok(strpos($r->evaluate('x.fix')['reason'], 'before 23.0.5') !== false, 'reason names the fixed version of the branch');

t_group('registry: backport');
$defs = array('x.back' => array('method' => 'GET', 'url' => '/emapiext/x', 'kind' => 'backport', 'core_endpoint' => 'GET /x',
	'core_since' => '23.0.0', 'core_class' => 'X', 'core_method' => 'get', 'core_file' => '/x/class/api_x.class.php'));
$r = new EmapiextRegistry('22.0.4', array(), null, $defs);
t_eq(true, $r->isActive('x.back'), 'no probe: active before core_since');
$r = new EmapiextRegistry('23.0.0', array(), null, $defs);
t_eq(false, $r->isActive('x.back'), 'no probe: inactive from core_since');
$r = new EmapiextRegistry('22.0.4', array(), function () {
	return true;
}, $defs);
t_eq(false, $r->isActive('x.back'), 'the core has the method: inactive whatever the version');
$r = new EmapiextRegistry('24.0.0', array(), function () {
	return false;
}, $defs);
t_eq(true, $r->isActive('x.back'), 'the core lacks the method: active whatever the version');
$r = new EmapiextRegistry('24.0.0', array(), function () {
	return null;
}, $defs);
t_eq(false, $r->isActive('x.back'), 'probe cannot tell: falls back on the version');

// ---------------------------------------------------------------- validator

t_group('validator: ids');
t_eq(12, EmapiextValidator::id(12), 'int');
t_eq(12, EmapiextValidator::id('12'), 'numeric string');
foreach (array(0, -1, '0', '-1', 'abc', '', null, '1.5', 1.5, '12abc', ' 12', array(1), true, '1e3', '0x1A') as $bad) {
	t_throws(400, function () use ($bad) {
		EmapiextValidator::id($bad);
	}, 'id refused: '.var_export($bad, true));
}
t_eq(null, EmapiextValidator::optionalId('', 'x'), 'optional id: empty');
t_eq(null, EmapiextValidator::optionalId(null, 'x'), 'optional id: null');
t_eq(7, EmapiextValidator::optionalId('7', 'x'), 'optional id: value');
t_throws(400, function () {
	EmapiextValidator::optionalId('0', 'x');
}, 'optional id: 0 is refused, not ignored');
t_throws(400, function () {
	EmapiextValidator::optionalId('abc', 'x');
}, 'optional id: abc');

t_group('validator: ids list');
t_eq(array(3, 1, 2), EmapiextValidator::idList(array(3, 1, '3', 2, 1)), 'duplicates removed, order kept');
t_throws(400, function () {
	EmapiextValidator::idList(array());
}, 'empty list');
t_throws(400, function () {
	EmapiextValidator::idList(null);
}, 'missing list');
t_throws(400, function () {
	EmapiextValidator::idList('1,2');
}, 'not an array');
t_throws(400, function () {
	EmapiextValidator::idList(array(1, 0, 3));
}, 'a 0 in the list');
t_throws(400, function () {
	EmapiextValidator::idList(array(1, 'abc'));
}, 'a string in the list');
t_eq(500, count(EmapiextValidator::idList(range(1, 500))), '500 ids accepted');
t_throws(400, function () {
	EmapiextValidator::idList(range(1, 501));
}, '501 ids refused');
t_eq(500, count(EmapiextValidator::idList(array_merge(range(1, 500), range(1, 300)))), '800 values but 500 distinct ids accepted');

t_group('validator: dates');
$d = EmapiextValidator::parseDate('2026-11-04');
t_eq(array('year' => 2026, 'month' => 11, 'day' => 4, 'hour' => 12, 'minute' => 0, 'second' => 0, 'with_hour' => 0), $d, 'date only is stored at 12:00 without hour');
$d = EmapiextValidator::parseDate('2026-11-04 09:30');
t_eq(array('year' => 2026, 'month' => 11, 'day' => 4, 'hour' => 9, 'minute' => 30, 'second' => 0, 'with_hour' => 1), $d, 'date with hour');
$d = EmapiextValidator::parseDate('2026-11-04T09:30:15');
t_eq(15, $d['second'], 'seconds and T separator');
$d = EmapiextValidator::parseDate('2026-11-04 09:30:00', 0);
t_eq(array(12, 0), array($d['hour'], $d['with_hour']), 'with_hour=0 forces a date-only line');
$d = EmapiextValidator::parseDate('2026-11-04 09:30:00', 'true');
t_eq(1, $d['with_hour'], 'with_hour as "true"');
foreach (array('', '04/11/2026', '2026-13-01', '2026-02-30', '2026-11-04 25:00', '2026-11-04 10:61', '2026-11-4', 'tomorrow', null, 20261104, '2026-11-04 09:30:00 extra') as $bad) {
	t_throws(400, function () use ($bad) {
		EmapiextValidator::parseDate($bad);
	}, 'date refused: '.var_export($bad, true));
}
t_throws(400, function () {
	EmapiextValidator::parseDate('2026-11-04', 1);
}, 'with_hour=1 without a time');
t_throws(400, function () {
	EmapiextValidator::parseDate('2026-11-04 10:00', 'maybe');
}, 'with_hour not a flag');
t_eq('2026-11-04', EmapiextValidator::dayFilter('2026-11-04', 'date_start'), 'day filter');
t_eq(null, EmapiextValidator::dayFilter('', 'date_start'), 'day filter not sent');
foreach (array('2026-11-04 10:00', '2026-02-30', "2026-11-04' OR 1=1", 'x') as $bad) {
	t_throws(400, function () use ($bad) {
		EmapiextValidator::dayFilter($bad, 'date_end');
	}, 'day filter refused: '.$bad);
}

t_group('validator: numbers and flags');
t_eq(array('limit' => 100, 'page' => 0), EmapiextValidator::paging('', ''), 'default paging');
t_eq(array('limit' => 500, 'page' => 3), EmapiextValidator::paging('500', '3'), 'max limit');
foreach (array(array('501', ''), array('0', ''), array('abc', ''), array('-1', ''), array('', '-1'), array('', 'x')) as $bad) {
	t_throws(400, function () use ($bad) {
		EmapiextValidator::paging($bad[0], $bad[1]);
	}, 'paging refused: '.implode('/', $bad));
}
t_eq(2700, EmapiextValidator::duration(2700), 'duration int');
t_eq(2700, EmapiextValidator::duration('2700'), 'duration string');
foreach (array(0, -5, 'abc', null, '', 1.5, '12.5') as $bad) {
	t_throws(400, function () use ($bad) {
		EmapiextValidator::duration($bad);
	}, 'duration refused: '.var_export($bad, true));
}
t_eq(0, EmapiextValidator::progress(0), 'progress 0');
t_eq(100, EmapiextValidator::progress('100'), 'progress 100');
foreach (array(101, -1, 'abc', '1000') as $bad) {
	t_throws(400, function () use ($bad) {
		EmapiextValidator::progress($bad);
	}, 'progress refused: '.var_export($bad, true));
}
foreach (array(array(null, 0), array('', 0), array(0, 0), array('0', 0), array(false, 0), array('false', 0), array(1, 1), array('1', 1), array(true, 1), array('true', 1)) as $c) {
	t_eq($c[1], EmapiextValidator::flag($c[0], 'f'), 'flag '.var_export($c[0], true));
}
foreach (array(2, 'yes', 'on', array()) as $bad) {
	t_throws(400, function () use ($bad) {
		EmapiextValidator::flag($bad, 'f');
	}, 'flag refused: '.var_export($bad, true));
}

t_group('validator: file names');
foreach (array('scan.pdf', 'Facture 2026-11.PDF', 'a.b.c.txt', 'x.php.txt', 'photo_1.jpeg') as $good) {
	t_eq($good, EmapiextValidator::filename($good), 'accepted: '.$good);
}
t_eq('scan.pdf', EmapiextValidator::filename('  scan.pdf '), 'trimmed');
$refused = array(
	'', ' ', '.', null, 12, '../a.pdf', '..\\a.pdf', 'a/b.pdf', 'a\\b.pdf', '/etc/passwd', 'a..pdf', "a\0.pdf", '.hidden', 'a<b.pdf', 'a|b.pdf', 'a:b.pdf', 'a?.pdf', 'a*.pdf', 'a".pdf',
	'x.php', 'x.PHP', 'X.PHtml', 'x.phtml', 'x.phar', 'x.PhAr', '.htaccess', 'a.htaccess', 'x.HTACCESS', '.user.ini', 'a.user.ini', 'A.USER.INI',
	'x.php.', 'x.php ', 'x.phtml...', 'x.php. .',
);
foreach ($refused as $bad) {
	t_throws(400, function () use ($bad) {
		EmapiextValidator::filename($bad);
	}, 'file name refused: '.var_export($bad, true));
}
t_eq(array('.php', '.phar', '.phtml', '.htaccess', '.user.ini'), EmapiextValidator::forbiddenExtensions(), 'the five refused extensions');

t_group('validator: base64, langcode, model');
t_eq('hello', EmapiextValidator::base64(base64_encode('hello')), 'valid base64');
t_eq('hello world!!', EmapiextValidator::base64(chunk_split(base64_encode('hello world!!'), 4, "\r\n")), 'line breaks accepted');
t_eq("\x00\xff", EmapiextValidator::base64(base64_encode("\x00\xff")), 'binary content');
foreach (array('', null, 'not base64!', 'aGVsbG8', '====', 'aGVs bG8=', array('a')) as $bad) {
	t_throws(400, function () use ($bad) {
		EmapiextValidator::base64($bad);
	}, 'base64 refused: '.var_export($bad, true));
}
t_eq('fr_FR', EmapiextValidator::langCode('fr_FR'), 'langcode');
t_eq('', EmapiextValidator::langCode(''), 'langcode not sent');
foreach (array('fr', 'fr-FR', 'FR_fr', '../fr_FR', 'fr_FR/..') as $bad) {
	t_throws(400, function () use ($bad) {
		EmapiextValidator::langCode($bad);
	}, 'langcode refused: '.$bad);
}
t_eq('sponge', EmapiextValidator::modelName('sponge'), 'model');
t_eq('', EmapiextValidator::modelName(null), 'model not sent');
foreach (array('generic_invoice_odt:/tmp/x.odt', '../crabe', 'a b', 'crabe.php', str_repeat('a', 65)) as $bad) {
	t_throws(400, function () use ($bad) {
		EmapiextValidator::modelName($bad);
	}, 'model refused: '.$bad);
}

// ---------------------------------------------------------------- documents table

t_group('documents: table of elements');
$elements = EmapiextDocuments::elements();
t_eq(array('invoice', 'supplier_invoice', 'order', 'supplier_order', 'proposal', 'supplier_proposal', 'contract', 'intervention', 'shipment',
	'expensereport', 'project', 'ticket', 'thirdparty'), array_keys($elements), 'the 13 elements of the specification');
foreach ($elements as $name => $def) {
	foreach (array('file', 'class', 'modules', 'write', 'resource', 'access', 'conf', 'subdir', 'dir', 'modulepart', 'attach', 'build', 'model_const', 'model_type') as $field) {
		t_ok(array_key_exists($field, $def), $name.' defines '.$field);
	}
	t_eq(true, $def['attach'], $name.' accepts attach');
	t_ok(in_array($def['dir'], array('ref', 'exdir', 'id'), true), $name.' has a known directory rule');
	t_ok(strpos($def['file'], '..') === false && $def['file'][0] === '/', $name.' class file is a core path');
	t_ok(count($def['write']) >= 1, $name.' has a write right');
	t_eq($def['build'], $def['model_const'] !== '', $name.': a default model constant exactly when build is allowed');
}
t_eq(false, $elements['thirdparty']['build'], 'thirdparty cannot be built');
t_eq('id', $elements['thirdparty']['dir'], 'thirdparty documents are stored by id');
t_eq('exdir', $elements['supplier_invoice']['dir'], 'supplier invoices use get_exdir()');
t_eq(array(array('ticket', 'write')), $elements['ticket']['write'], 'ticket write right');
t_eq(array(array('fournisseur', 'facture', 'creer'), array('supplier_invoice', 'creer')), $elements['supplier_invoice']['write'], 'supplier invoice write rights');
t_eq('/sending', $elements['shipment']['subdir'], 'shipments are under /sending');
t_eq('Facture', EmapiextDocuments::element('invoice')['class'], 'element() returns the definition');
foreach (array('', null, 'product', 'Invoice', '../invoice', 'facture', array('invoice'), 12) as $bad) {
	t_throws(400, function () use ($bad) {
		EmapiextDocuments::element($bad);
	}, 'element refused: '.var_export($bad, true));
}

// ---------------------------------------------------------------- source rules

t_group('sources');
$files = array();
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($ROOT, FilesystemIterator::SKIP_DOTS));
foreach ($it as $file) {
	$path = (string) $file;
	if (substr($path, -4) === '.php' && strpos($path, '/tests/') === false && strpos($path, '/vendor/') === false && strpos($path, '/build/') === false && strpos($path, '/dist/') === false) {
		$files[] = $path;
	}
}
t_ok(count($files) >= 11, 'module PHP files found ('.count($files).')');
foreach ($files as $path) {
	$src = (string) file_get_contents($path);
	$rel = substr($path, strlen($ROOT) + 1);
	t_ok(!preg_match('~[\'"/]custom/emapiext~', $src) && strpos($src, "'/custom/") === false, $rel.': no hard-coded /custom/ path');
	t_ok(!preg_match('/\b(str_contains|str_starts_with|str_ends_with|array_is_list|get_debug_type)\s*\(/', $src), $rel.': no PHP 8 only function');
	t_ok(!preg_match('/\?->|\bmatch\s*\(|\benum\s+\w+\s*(\{|:)|\breadonly\s+(public|private|protected)|#\[[A-Z]/', $src), $rel.': no PHP 8 only syntax');
	t_ok(strpos($src, 'GNU General Public License') !== false, $rel.': GPL header');
}
$api = (string) file_get_contents($ROOT.'/class/api_emapiext.class.php');
t_eq(15, preg_match_all('/^\s*\*\s*@url\s+(GET|POST|PUT|DELETE)\s+\S+/m', $api, $m), '15 routes declared in the API class');
$declared = array();
preg_match_all('/^\s*\*\s*@url\s+(GET|POST|PUT|DELETE)\s+(\S+)/m', $api, $m, PREG_SET_ORDER);
foreach ($m as $one) {
	$declared[] = $one[1].' /emapiext/'.$one[2];
}
$registered = array();
foreach (EmapiextRegistry::definitions() as $def) {
	$registered[] = $def['method'].' '.$def['url'];
}
sort($declared);
sort($registered);
t_eq($registered, $declared, 'routes of the API class = endpoints of the registry');
foreach (EmapiextRegistry::definitions() as $key => $def) {
	if (!empty($def['always'])) {
		continue; // GET status is not subject to the registry
	}
	t_ok(strpos($api, "\$this->run('".$key."'") !== false, 'API class runs the registry key '.$key);
}
t_eq(1, preg_match("/this->version = '([^']+)'/", (string) file_get_contents($ROOT.'/core/modules/modEmapiext.class.php'), $mv), 'descriptor version found');
t_eq(EmapiextRegistry::MODULE_VERSION, $mv[1], 'descriptor version = EmapiextRegistry::MODULE_VERSION');

t_group('lang files');
$keys = array();
foreach (array('fr_FR', 'en_US') as $lang) {
	$keys[$lang] = array();
	foreach (file($ROOT.'/langs/'.$lang.'/emapiext.lang') as $line) {
		if (preg_match('/^([A-Za-z0-9_]+)\s*=\s*(.*)$/', trim($line), $mm)) {
			t_ok(!isset($keys[$lang][$mm[1]]), $lang.': key '.$mm[1].' defined once');
			t_ok($mm[2] !== '', $lang.': key '.$mm[1].' has a text');
			$keys[$lang][$mm[1]] = $mm[2];
		}
	}
}
t_eq(array(), array_values(array_diff(array_keys($keys['en_US']), array_keys($keys['fr_FR']))), 'every English key exists in French');
t_eq(array(), array_values(array_diff(array_keys($keys['fr_FR']), array_keys($keys['en_US']))), 'every French key exists in English');
$used = array();
foreach ($files as $path) {
	preg_match_all("/trans\('(Emapiext[A-Za-z0-9_]*)'/", (string) file_get_contents($path), $mm);
	foreach ($mm[1] as $k) {
		$used[$k] = 1;
	}
}
foreach (array_keys($used) as $k) {
	if (substr($k, -1) === '_') {
		continue; // dynamic key: prefix only
	}
	t_ok(isset($keys['en_US'][$k]), 'translation key used and defined: '.$k);
}
foreach (array('addition', 'backport', 'fix') as $kind) {
	t_ok(isset($keys['en_US']['EmapiextKind_'.$kind]), 'kind label '.$kind);
}
foreach (array('auto', 'on', 'off') as $mode) {
	t_ok(isset($keys['en_US']['EmapiextMode_'.$mode]), 'mode label '.$mode);
}

// ---------------------------------------------------------------- result

echo 'PHP '.PHP_VERSION.': '.$GLOBALS['T']['pass'].' assertions passed, '.$GLOBALS['T']['fail']." failed\n";
exit($GLOBALS['T']['fail'] ? 1 : 0);
