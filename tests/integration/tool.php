<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 * GPL v3 or later.
 *
 * Helper of the integration tests, run INSIDE the Dolibarr web container (CLI only).
 * It does what the REST API cannot do: enable modules, create the test users and their
 * API keys, flip a constant, abandon an invoice, set a leave balance, then put everything back.
 *
 *   php tool.php prepare [--shared]      enable modules + default models, create the test administrator
 *   php tool.php users <socid>           create the limited / subordinate / external test users
 *   php tool.php const <NAME> [<value>]  set (or delete when no value) a constant; prints the old value
 *   php tool.php abandon <invoiceid>     mark an invoice as abandoned
 *   php tool.php balance <userid> <typeid> <value>
 *   php tool.php query <what> <id>       read a value straight from the database (checks)
 *   php tool.php cleanup                 delete test users and data, restore constants and modules
 *
 * --shared (shared instance): no module other than emapiext is enabled, no constant of
 * another module is created.
 * Everything created is prefixed TEST-APIEXT. The state needed to restore the instance is
 * kept in <documents>/emapiext-test-state.json.
 */

if (php_sapi_name() !== 'cli') {
	exit(1);
}
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['REQUEST_URI'] = '';
define('NOSESSION', 1);
define('NOREQUIREMENU', 1);
define('NOLOGIN', 1);
define('NOCSRFCHECK', 1);
$master = getenv('DOL_HTDOCS') ? rtrim(getenv('DOL_HTDOCS'), '/') : '/var/www/html';
require $master.'/master.inc.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once DOL_DOCUMENT_ROOT.'/user/class/user.class.php';

$langs->setDefaultLang('en_US');
$langs->loadLangs(array('main', 'admin'));

// What this tool does (creating and deleting test users, sweeping test objects) must not be
// written to the agenda of the instance: the automatic events are switched off for this process only.
if (isset($conf->modules) && is_array($conf->modules)) {
	unset($conf->modules['agenda']);
}
if (isset($conf->agenda) && is_object($conf->agenda)) {
	$conf->agenda->enabled = 0;
}

$PREFIX = 'TEST-APIEXT';
$STATE_FILE = DOL_DATA_ROOT.'/emapiext-test-state.json';
$mode = isset($argv[1]) ? $argv[1] : '';

/**
 * @return array<string,mixed>
 */
function tool_state()
{
	global $STATE_FILE;
	$state = is_file($STATE_FILE) ? json_decode((string) file_get_contents($STATE_FILE), true) : null;
	return is_array($state) ? $state : array('modules_enabled' => array(), 'consts' => array(), 'shared' => 0);
}

/**
 * @param array<string,mixed> $state State
 * @return void
 */
function tool_save(array $state)
{
	global $STATE_FILE;
	file_put_contents($STATE_FILE, json_encode($state));
}

/**
 * @return string[] Names of the MAIN_MODULE_* constants set
 */
function tool_modules()
{
	global $db, $conf;
	$out = array();
	$resql = $db->query("SELECT name FROM ".MAIN_DB_PREFIX."const WHERE name LIKE 'MAIN\\_MODULE\\_%' AND entity IN (0, ".((int) $conf->entity).") AND value <> '0' AND value <> ''");
	while ($obj = $db->fetch_object($resql)) {
		if (preg_match('/^MAIN_MODULE_[A-Z0-9]+$/', $obj->name)) {
			$out[] = $obj->name;
		}
	}
	sort($out);
	return $out;
}

/**
 * Remember the value of a constant before the first change, then change it.
 *
 * @param array<string,mixed> $state State (by reference)
 * @param string              $name  Constant
 * @param string|null         $value New value, null to delete
 * @return string Old value
 */
function tool_const(array &$state, $name, $value)
{
	global $db, $conf;
	$resql = $db->query("SELECT value FROM ".MAIN_DB_PREFIX."const WHERE name = '".$db->escape($name)."' AND entity = ".((int) $conf->entity));
	$obj = $resql ? $db->fetch_object($resql) : null;
	$old = $obj ? (string) $obj->value : null;
	if (!array_key_exists($name, $state['consts'])) {
		$state['consts'][$name] = $old;
	}
	if ($value === null) {
		dolibarr_del_const($db, $name, $conf->entity);
	} else {
		dolibarr_set_const($db, $name, $value, 'chaine', 0, '', $conf->entity);
	}
	return (string) $old;
}

/**
 * Grant one right to a user.
 *
 * @param User        $u        User
 * @param string      $module   Module of the right
 * @param string      $perms    Permission
 * @param string|null $subperms Sub-permission
 * @return int 1 when the right exists and was granted
 */
function tool_grant($u, $module, $perms, $subperms = null)
{
	global $db, $conf;
	$sql = "SELECT id FROM ".MAIN_DB_PREFIX."rights_def WHERE module = '".$db->escape($module)."' AND perms = '".$db->escape($perms)."'";
	$sql .= $subperms === null ? " AND (subperms IS NULL OR subperms = '')" : " AND subperms = '".$db->escape($subperms)."'";
	$sql .= " AND entity = ".((int) $conf->entity);
	$resql = $db->query($sql);
	$n = 0;
	while ($resql && ($obj = $db->fetch_object($resql))) {
		$u->addrights((int) $obj->id, '', '', $conf->entity, 1);
		$n++;
	}
	return $n ? 1 : 0;
}

/**
 * Create (or reuse) a test user and give it a fresh API key.
 *
 * @param string $login  Login
 * @param int    $admin  1 for an administrator
 * @param int    $socid  Third party of an external user
 * @param int    $bossId Supervisor
 * @return array{id:int,login:string,key:string}
 */
function tool_user($login, $admin = 0, $socid = 0, $bossId = 0)
{
	global $db, $conf, $user;
	$u = new User($db);
	if ($u->fetch(0, $login) <= 0) {
		$u = new User($db);
		$u->login = $login;
		$u->lastname = $login;
		$u->firstname = 'Test';
		$u->admin = $admin;
		$u->entity = $conf->entity;
		$u->employee = 1;
		$u->email = strtolower($login).'@example.com';
		if ($socid > 0) {
			$u->socid = $socid;
			$u->fk_soc = $socid;
		}
		if ($bossId > 0) {
			$u->fk_user = $bossId;
		}
		$id = $u->create($user);
		if ($id <= 0) {
			fwrite(STDERR, "cannot create user $login: ".$u->error." ".implode(',', (array) $u->errors)."\n");
			exit(2);
		}
		$u->fetch($id);
	}
	$key = 'tapx'.bin2hex(random_bytes(16));
	$u->api_key = $key;
	if ($socid > 0) {
		$u->socid = $socid;
		$u->fk_soc = $socid;
	}
	if ($bossId > 0) {
		$u->fk_user = $bossId;
	}
	if ($u->update($user) < 0) {
		fwrite(STDERR, "cannot update user $login: ".$u->error."\n");
		exit(2);
	}
	// A few versions do not store the third party of an external user in update().
	if ($socid > 0) {
		$db->query("UPDATE ".MAIN_DB_PREFIX."user SET fk_soc = ".((int) $socid)." WHERE rowid = ".((int) $u->id));
	}
	// Multicompany in transverse mode: the core only lets a user be reached through a group of the entity.
	if (getDolGlobalString('MULTICOMPANY_TRANSVERSE_MODE')) {
		require_once DOL_DOCUMENT_ROOT.'/user/class/usergroup.class.php';
		$g = new UserGroup($db);
		if ($g->fetch(0, 'TEST-APIEXT-group') <= 0 || empty($g->id)) {
			$g = new UserGroup($db);
			$g->name = 'TEST-APIEXT-group';
			$g->nom = 'TEST-APIEXT-group';
			$g->entity = $conf->entity;
			$g->create();
		}
		if (!empty($g->id)) {
			$u->SetInGroup($g->id, $conf->entity);
		}
	}
	return array('id' => (int) $u->id, 'login' => $login, 'key' => $key);
}

// The tool acts as the first administrator of the instance.
$user = new User($db);
$resql = $db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."user WHERE admin = 1 AND statut = 1 AND entity IN (0, ".((int) $conf->entity).") ORDER BY rowid LIMIT 1");
$obj = $db->fetch_object($resql);
$user->fetch($obj->rowid);
if (method_exists($user, 'loadRights')) {
	$user->loadRights();
} else {
	$user->getrights();
}

if ($mode === 'prepare') {
	$shared = in_array('--shared', $argv, true) ? 1 : 0;
	$state = tool_state();
	$state['shared'] = $shared;
	if (empty($state['started'])) {
		$state['started'] = dol_now() - 60;
	}
	$before = tool_modules();
	$log = array();

	if (!$shared) {
		$wanted = array('modApi', 'modSociete', 'modProduct', 'modService', 'modProjet', 'modFacture', 'modPropale', 'modCommande', 'modFournisseur',
			'modContrat', 'modFicheinter', 'modExpenseReport', 'modHoliday', 'modTicket', 'modSupplierProposal', 'modExpedition');
		foreach ($wanted as $module) {
			// A module that is already enabled is left exactly as it is (no init() replayed).
			$probe = new stdClass();
			if (is_readable(DOL_DOCUMENT_ROOT.'/core/modules/'.$module.'.class.php')) {
				require_once DOL_DOCUMENT_ROOT.'/core/modules/'.$module.'.class.php';
				$probe = new $module($db);
			}
			if (!empty($probe->const_name) && getDolGlobalString($probe->const_name)) {
				continue;
			}
			$res = activateModule($module);
			if (!empty($res['errors'])) {
				$log[] = $module.': '.implode(' | ', $res['errors']);
			}
		}
		// A default PDF model where none is set, so that documents/build has something to use.
		$models = array(
			'FACTURE_ADDON_PDF' => array('crabe', 'sponge'), 'INVOICE_SUPPLIER_ADDON_PDF' => array('canelle'), 'PROPALE_ADDON_PDF' => array('azur', 'cyan'),
			'COMMANDE_ADDON_PDF' => array('einstein', 'eratosthene'), 'COMMANDE_SUPPLIER_ADDON_PDF' => array('muscadet', 'cornas'), 'CONTRACT_ADDON_PDF' => array('strato'),
			'FICHEINTER_ADDON_PDF' => array('soleil'), 'EXPENSEREPORT_ADDON_PDF' => array('standard'), 'PROJECT_ADDON_PDF' => array('baleine'),
			'TICKET_ADDON_PDF' => array('generic_ticket_odt'), 'SUPPLIER_PROPOSAL_ADDON_PDF' => array('aurore'), 'EXPEDITION_ADDON_PDF' => array('rouget'),
		);
		foreach ($models as $const => $candidates) {
			// Read in the database: the modules enabled just above wrote their own default there.
			$current = '';
			$resql = $db->query("SELECT value FROM ".MAIN_DB_PREFIX."const WHERE name = '".$db->escape($const)."' AND entity IN (0, ".((int) $conf->entity).") ORDER BY entity DESC");
			if ($resql && ($obj = $db->fetch_object($resql))) {
				$current = (string) $obj->value;
			}
			if ($current === '' && $const !== 'TICKET_ADDON_PDF') {
				tool_const($state, $const, $candidates[0]);
			}
		}
	}
	// No e-mail leaves the instance during the tests (ticket creation notifies); restored by cleanup.
	if (getDolGlobalString('MAIN_DISABLE_ALL_MAILS') !== '1') {
		tool_const($state, 'MAIN_DISABLE_ALL_MAILS', '1');
	}
	$res = activateModule('modEmapiext');
	if (!empty($res['errors'])) {
		$log[] = 'modEmapiext: '.implode(' | ', $res['errors']);
	}
	$after = tool_modules();
	$state['modules_enabled'] = array_values(array_unique(array_merge($state['modules_enabled'], array_values(array_diff($after, $before)))));
	tool_save($state);

	$admin = tool_user($PREFIX.'-admin', 1);
	// A password, for the checks done through the web interface (setup page, "Linked files" tabs).
	$u = new User($db);
	$u->fetch($admin['id']);
	$admin['password'] = 'Tapx-'.bin2hex(random_bytes(8)).'-9';
	$u->setPassword($user, $admin['password'], 0, 1, 1);
	// An administrator holds no right by itself through the API: give it every right of the enabled modules.
	$u = new User($db);
	$u->fetch($admin['id']);
	$u->addrights(0, 'allmodules', '', $conf->entity, 1);
	echo json_encode(array('version' => DOL_VERSION, 'php' => PHP_VERSION, 'shared' => $shared, 'admin' => $admin,
		'modules_enabled_now' => $state['modules_enabled'], 'log' => $log, 'upload_kb' => getDolGlobalInt('MAIN_UPLOAD_DOC'),
		'modules' => $after)), "\n";
	exit(0);
}

if ($mode === 'users') {
	$socid = isset($argv[2]) ? (int) $argv[2] : 0;
	$limited = tool_user($PREFIX.'-limited');
	$sub = tool_user($PREFIX.'-sub', 0, 0, $limited['id']);
	$external = tool_user($PREFIX.'-external', 0, $socid);

	// Limited: read rights only (and the leave read right, without readall).
	$u = new User($db);
	$u->fetch($limited['id']);
	foreach (array(array('projet', 'lire'), array('projet', 'all', 'lire'), array('facture', 'lire'), array('societe', 'lire'), array('societe', 'client', 'voir'),
		array('holiday', 'read'), array('ticket', 'read'), array('expensereport', 'lire'), array('fournisseur', 'lire'), array('fournisseur', 'facture', 'lire'),
		array('propal', 'lire'), array('commande', 'lire'), array('contrat', 'lire'), array('ficheinter', 'lire'), array('user', 'user', 'lire')) as $r) {
		tool_grant($u, $r[0], $r[1], isset($r[2]) ? $r[2] : null);
	}
	// External: read and write on what an external user may hold, but tied to its third party.
	$u = new User($db);
	$u->fetch($external['id']);
	foreach (array(array('projet', 'lire'), array('projet', 'creer'), array('projet', 'all', 'lire'), array('projet', 'all', 'creer'), array('facture', 'lire'), array('facture', 'creer'),
		array('societe', 'lire'), array('societe', 'creer'), array('propal', 'lire'), array('propal', 'creer'), array('commande', 'lire'), array('commande', 'creer'),
		array('ticket', 'read'), array('ticket', 'write'), array('ticket', 'delete'), array('holiday', 'read'), array('contrat', 'lire'), array('contrat', 'creer')) as $r) {
		tool_grant($u, $r[0], $r[1], isset($r[2]) ? $r[2] : null);
	}
	// Timekeeper: writes projects and time, only reads invoices.
	$timekeeper = tool_user($PREFIX.'-timekeeper');
	$u = new User($db);
	$u->fetch($timekeeper['id']);
	foreach (array(array('projet', 'lire'), array('projet', 'creer'), array('projet', 'all', 'lire'), array('projet', 'all', 'creer'), array('facture', 'lire'),
		array('societe', 'lire'), array('societe', 'client', 'voir')) as $r) {
		tool_grant($u, $r[0], $r[1], isset($r[2]) ? $r[2] : null);
	}
	echo json_encode(array('limited' => $limited, 'sub' => $sub, 'external' => $external, 'timekeeper' => $timekeeper)), "\n";
	exit(0);
}

if ($mode === 'const') {
	$state = tool_state();
	$old = tool_const($state, $argv[2], isset($argv[3]) ? $argv[3] : null);
	tool_save($state);
	echo json_encode(array('old' => $old)), "\n";
	exit(0);
}

if ($mode === 'abandon') {
	require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
	$f = new Facture($db);
	$f->fetch((int) $argv[2]);
	$res = $f->setCanceled($user, 'abandon', 'TEST-APIEXT');
	$f->fetch((int) $argv[2]);
	echo json_encode(array('result' => $res, 'status' => (int) (isset($f->status) ? $f->status : $f->statut))), "\n";
	exit(0);
}

if ($mode === 'status') {
	// Give a status to a TEST draft invoice straight in the database: no trigger runs and no
	// number is taken. For instances where validating an invoice would wake other modules up.
	$id = (int) $argv[2];
	$status = (int) $argv[3];
	$sql = "UPDATE ".MAIN_DB_PREFIX."facture SET fk_statut = ".$status.", paye = ".($status === 2 ? 1 : 0);
	$sql .= " WHERE rowid = ".$id." AND note_private LIKE '".$db->escape($PREFIX)."%'";
	$db->query($sql);
	echo json_encode(array('ok' => $db->affected_rows(true), 'status' => $status)), "\n";
	exit(0);
}

if ($mode === 'balance') {
	$uid = (int) $argv[2];
	$tid = (int) $argv[3];
	$val = (float) $argv[4];
	$resql = $db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."holiday_users WHERE fk_user = ".$uid." AND fk_type = ".$tid);
	if ($resql && $db->fetch_object($resql)) {
		$db->query("UPDATE ".MAIN_DB_PREFIX."holiday_users SET nb_holiday = ".$val." WHERE fk_user = ".$uid." AND fk_type = ".$tid);
	} else {
		$db->query("INSERT INTO ".MAIN_DB_PREFIX."holiday_users (fk_user, fk_type, nb_holiday) VALUES (".$uid.", ".$tid.", ".$val.")");
	}
	echo json_encode(array('ok' => 1)), "\n";
	exit(0);
}

if ($mode === 'fixture') {
	// Objects that the REST API of the core cannot create on every version: a draft shipment and a draft supplier proposal.
	$socid = (int) $argv[2];
	$out = array('shipment' => 0, 'supplier_proposal' => 0, 'errors' => array());
	if (isModEnabled('supplier_proposal')) {
		require_once DOL_DOCUMENT_ROOT.'/supplier_proposal/class/supplier_proposal.class.php';
		$o = new SupplierProposal($db);
		$o->socid = $socid;
		$o->datec = dol_now();
		$o->note_private = $PREFIX;
		$res = $o->create($user);
		if ($res > 0) {
			$out['supplier_proposal'] = (int) $o->id;
		} else {
			$out['errors'][] = 'supplier_proposal: '.$o->error.' '.implode(',', (array) $o->errors);
		}
	}
	if (isModEnabled('expedition') || isModEnabled('shipping')) {
		require_once DOL_DOCUMENT_ROOT.'/expedition/class/expedition.class.php';
		$o = new Expedition($db);
		$o->socid = $socid;
		$o->note_private = $PREFIX;
		$o->date_delivery = dol_now();
		$res = $o->create($user);
		if ($res > 0) {
			$out['shipment'] = (int) $o->id;
		} else {
			$out['errors'][] = 'shipment: '.$o->error.' '.implode(',', (array) $o->errors);
		}
	}
	echo json_encode($out), "\n";
	exit(0);
}

if ($mode === 'entity') {
	// Move a TEST row to another entity (and back), to test the multi-company checks.
	$tables = array('facture' => 'facture', 'projet' => 'projet');
	$table = isset($tables[$argv[2]]) ? $tables[$argv[2]] : '';
	if ($table === '') {
		exit(1);
	}
	$db->query("UPDATE ".MAIN_DB_PREFIX.$table." SET entity = ".((int) $argv[4])." WHERE rowid = ".((int) $argv[3]));
	echo json_encode(array('ok' => $db->affected_rows(true))), "\n";
	exit(0);
}

if ($mode === 'query') {
	$what = $argv[2];
	$id = (int) $argv[3];
	$out = null;
	if ($what === 'timespent') {
		$resql = $db->query("SELECT * FROM ".MAIN_DB_PREFIX."element_time WHERE rowid = ".$id);
		$out = $resql ? $db->fetch_object($resql) : null;
	} elseif ($what === 'ecm') {
		// Rows indexed for a source object id; $argv[4] = table_element
		$resql = $db->query("SELECT filepath, filename, gen_or_uploaded, src_object_type FROM ".MAIN_DB_PREFIX."ecm_files WHERE src_object_id = ".$id." AND src_object_type = '".$db->escape($argv[4])."'");
		$out = array();
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$out[] = $obj;
		}
	} elseif ($what === 'ticket') {
		$resql = $db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."ticket WHERE rowid = ".$id);
		$out = ($resql && $db->fetch_object($resql)) ? 1 : 0;
	} elseif ($what === 'user') {
		$resql = $db->query("SELECT rowid, admin, fk_soc, fk_user FROM ".MAIN_DB_PREFIX."user WHERE rowid = ".$id);
		$out = $resql ? $db->fetch_object($resql) : null;
	} elseif ($what === 'firstadmin') {
		$out = (int) $user->id;
	}
	echo json_encode(array('result' => $out)), "\n";
	exit(0);
}

if ($mode === 'cleanup') {
	$state = tool_state();
	$out = array();
	$like = $db->escape($PREFIX).'%';

	// Leftover business data (the HTTP scenarios delete their own; this is the safety net).
	$sweep = array(
		array('/ticket/class/ticket.class.php', 'Ticket', "SELECT rowid FROM ".MAIN_DB_PREFIX."ticket WHERE subject LIKE '".$like."'"),
		array('/expensereport/class/expensereport.class.php', 'ExpenseReport', "SELECT rowid FROM ".MAIN_DB_PREFIX."expensereport WHERE note_private LIKE '".$like."'"),
		array('/fichinter/class/fichinter.class.php', 'Fichinter', "SELECT rowid FROM ".MAIN_DB_PREFIX."fichinter WHERE description LIKE '".$like."'"),
		array('/contrat/class/contrat.class.php', 'Contrat', "SELECT c.rowid FROM ".MAIN_DB_PREFIX."contrat c JOIN ".MAIN_DB_PREFIX."societe s ON s.rowid = c.fk_soc WHERE s.nom LIKE '".$like."'"),
		array('/fourn/class/fournisseur.commande.class.php', 'CommandeFournisseur', "SELECT c.rowid FROM ".MAIN_DB_PREFIX."commande_fournisseur c JOIN ".MAIN_DB_PREFIX."societe s ON s.rowid = c.fk_soc WHERE s.nom LIKE '".$like."'"),
		array('/fourn/class/fournisseur.facture.class.php', 'FactureFournisseur', "SELECT c.rowid FROM ".MAIN_DB_PREFIX."facture_fourn c JOIN ".MAIN_DB_PREFIX."societe s ON s.rowid = c.fk_soc WHERE s.nom LIKE '".$like."'"),
		array('/commande/class/commande.class.php', 'Commande', "SELECT c.rowid FROM ".MAIN_DB_PREFIX."commande c JOIN ".MAIN_DB_PREFIX."societe s ON s.rowid = c.fk_soc WHERE s.nom LIKE '".$like."'"),
		array('/expedition/class/expedition.class.php', 'Expedition', "SELECT c.rowid FROM ".MAIN_DB_PREFIX."expedition c JOIN ".MAIN_DB_PREFIX."societe s ON s.rowid = c.fk_soc WHERE s.nom LIKE '".$like."'"),
		array('/supplier_proposal/class/supplier_proposal.class.php', 'SupplierProposal', "SELECT c.rowid FROM ".MAIN_DB_PREFIX."supplier_proposal c JOIN ".MAIN_DB_PREFIX."societe s ON s.rowid = c.fk_soc WHERE s.nom LIKE '".$like."'"),
		array('/comm/propal/class/propal.class.php', 'Propal', "SELECT c.rowid FROM ".MAIN_DB_PREFIX."propal c JOIN ".MAIN_DB_PREFIX."societe s ON s.rowid = c.fk_soc WHERE s.nom LIKE '".$like."'"),
	);
	foreach ($sweep as $s) {
		$resql = @$db->query($s[2]);
		$ids = array();
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$ids[] = (int) $obj->rowid;
		}
		if (empty($ids)) {
			continue;
		}
		require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';
		require_once DOL_DOCUMENT_ROOT.$s[0];
		foreach ($ids as $id) {
			$o = new $s[1]($db);
			$o->fetch($id);
			$res = $o->delete($user);
			$out[] = 'swept '.$s[1].' '.$id.': '.$res;
		}
	}
	// Time spent of test projects, invoices of test third parties, projects, third parties, products.
	$db->query("DELETE FROM ".MAIN_DB_PREFIX."element_time WHERE elementtype = 'task' AND fk_element IN (SELECT pt.rowid FROM ".MAIN_DB_PREFIX."projet_task pt JOIN ".MAIN_DB_PREFIX."projet p ON p.rowid = pt.fk_projet WHERE p.title LIKE '".$like."')");
	$n = $db->affected_rows(true);
	if ($n) {
		$out[] = 'swept time spent lines: '.$n;
	}
	require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
	$resql = $db->query("SELECT f.rowid FROM ".MAIN_DB_PREFIX."facture f JOIN ".MAIN_DB_PREFIX."societe s ON s.rowid = f.fk_soc WHERE s.nom LIKE '".$like."'");
	$ids = array();
	while ($resql && ($obj = $db->fetch_object($resql))) {
		$ids[] = (int) $obj->rowid;
	}
	// Invoices whose status was set by "status" are drafts again before they are deleted.
	$db->query("UPDATE ".MAIN_DB_PREFIX."facture SET fk_statut = 0, paye = 0 WHERE ref LIKE '(PROV%' AND fk_statut <> 0 AND note_private LIKE '".$like."'");
	foreach ($ids as $id) {
		$f = new Facture($db);
		$f->fetch($id);
		$res = $f->delete($user, 0, 0);
		if ($res <= 0) {
			// A validated invoice that is not the last one cannot be deleted by the class: test data only, remove the rows.
			$db->query("DELETE FROM ".MAIN_DB_PREFIX."facturedet WHERE fk_facture = ".$id);
			$db->query("DELETE FROM ".MAIN_DB_PREFIX."facture_extrafields WHERE fk_object = ".$id);
			$db->query("DELETE FROM ".MAIN_DB_PREFIX."element_contact WHERE element_id = ".$id." AND fk_c_type_contact IN (SELECT rowid FROM ".MAIN_DB_PREFIX."c_type_contact WHERE element = 'facture')");
			$db->query("DELETE FROM ".MAIN_DB_PREFIX."facture WHERE rowid = ".$id);
			$res = 'rows removed';
		}
		$out[] = 'swept Facture '.$id.': '.$res;
	}
	if (is_readable(DOL_DOCUMENT_ROOT.'/projet/class/project.class.php')) {
		require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';
		$resql = $db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."projet WHERE title LIKE '".$like."'");
		$ids = array();
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$ids[] = (int) $obj->rowid;
		}
		foreach ($ids as $id) {
			$o = new Project($db);
			$o->fetch($id);
			$out[] = 'swept Project '.$id.': '.$o->delete($user);
		}
	}
	require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
	$resql = $db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."product WHERE ref LIKE '".$like."'");
	$ids = array();
	while ($resql && ($obj = $db->fetch_object($resql))) {
		$ids[] = (int) $obj->rowid;
	}
	foreach ($ids as $id) {
		$o = new Product($db);
		$o->fetch($id);
		$res = $o->delete($user);
		if ($res <= 0) {
			foreach (array('product_extrafields' => 'fk_object', 'product_lang' => 'fk_product', 'product_price' => 'fk_product') as $t => $c) {
				$db->query("DELETE FROM ".MAIN_DB_PREFIX.$t." WHERE ".$c." = ".$id);
			}
			$db->query("DELETE FROM ".MAIN_DB_PREFIX."product WHERE rowid = ".$id);
			$res = 'rows removed';
		}
		$out[] = 'swept Product '.$id.': '.$res;
	}

	// Test users (their rights and leave balances with them).
	$resql = $db->query("SELECT rowid, login FROM ".MAIN_DB_PREFIX."user WHERE login LIKE '".$like."'");
	$users = array();
	while ($resql && ($obj = $db->fetch_object($resql))) {
		$users[(int) $obj->rowid] = $obj->login;
	}
	// Automatic agenda events written while the test users were calling the API.
	if (!empty($users)) {
		$in = implode(',', array_map('intval', array_keys($users)));
		$db->query("DELETE FROM ".MAIN_DB_PREFIX."actioncomm_resources WHERE fk_actioncomm IN (SELECT id FROM ".MAIN_DB_PREFIX."actioncomm WHERE fk_user_author IN (".$in."))");
		$db->query("DELETE FROM ".MAIN_DB_PREFIX."actioncomm_extrafields WHERE fk_object IN (SELECT id FROM ".MAIN_DB_PREFIX."actioncomm WHERE fk_user_author IN (".$in."))");
		$db->query("DELETE FROM ".MAIN_DB_PREFIX."actioncomm WHERE fk_user_author IN (".$in.")");
		$n = (int) $db->affected_rows(true);
		if ($n) {
			$out[] = 'agenda events of the test users removed: '.$n;
		}
	}
	foreach ($users as $id => $login) {
		$db->query("DELETE FROM ".MAIN_DB_PREFIX."holiday_users WHERE fk_user = ".$id);
		$db->query("DELETE FROM ".MAIN_DB_PREFIX."holiday_logs WHERE fk_user_update = ".$id);
		$u = new User($db);
		$u->fetch($id);
		$res = $u->delete($user);
		if ($res <= 0) {
			$db->query("DELETE FROM ".MAIN_DB_PREFIX."user_rights WHERE fk_user = ".$id);
			$db->query("DELETE FROM ".MAIN_DB_PREFIX."user_extrafields WHERE fk_object = ".$id);
			$db->query("DELETE FROM ".MAIN_DB_PREFIX."user_param WHERE fk_user = ".$id);
			$db->query("DELETE FROM ".MAIN_DB_PREFIX."user WHERE rowid = ".$id);
			$res = 'rows removed';
		}
		$out[] = 'user '.$login.': '.$res;
	}

	$resql = $db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."usergroup WHERE nom LIKE '".$like."'");
	while ($resql && ($obj = $db->fetch_object($resql))) {
		$db->query("DELETE FROM ".MAIN_DB_PREFIX."usergroup_user WHERE fk_usergroup = ".((int) $obj->rowid));
		$db->query("DELETE FROM ".MAIN_DB_PREFIX."usergroup_rights WHERE fk_usergroup = ".((int) $obj->rowid));
		$db->query("DELETE FROM ".MAIN_DB_PREFIX."usergroup_extrafields WHERE fk_object = ".((int) $obj->rowid));
		$db->query("DELETE FROM ".MAIN_DB_PREFIX."usergroup WHERE rowid = ".((int) $obj->rowid));
		$out[] = 'test group removed';
	}

	require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
	$resql = $db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."societe WHERE nom LIKE '".$like."'");
	$ids = array();
	while ($resql && ($obj = $db->fetch_object($resql))) {
		$ids[] = (int) $obj->rowid;
	}
	foreach ($ids as $id) {
		$o = new Societe($db);
		$o->fetch($id);
		$out[] = 'swept Societe '.$id.': '.$o->delete($id, $user);
	}

	// Files: what the core leaves on disk when an object is deleted (ticket directories before
	// Dolibarr 20, for instance). Only files carrying the test prefix, then their empty directories.
	$nfiles = 0;
	if (is_dir(DOL_DATA_ROOT)) {
		$dirs = array();
		$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(DOL_DATA_ROOT, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
		foreach ($it as $file) {
			if ($file->isFile() && strpos($file->getFilename(), $PREFIX) === 0) {
				$dirs[dirname($file->getPathname())] = 1;
				if (@unlink($file->getPathname())) {
					$nfiles++;
				}
			}
		}
		foreach (array_keys($dirs) as $dir) {
			@rmdir($dir); // only when empty
		}
	}
	if ($nfiles) {
		$out[] = 'test files removed from the documents directory: '.$nfiles;
	}
	// Index rows of the test files, and of the documents generated during the run whose directory is gone.
	$db->query("DELETE FROM ".MAIN_DB_PREFIX."ecm_files WHERE filename LIKE '".$like."'");
	$necm = (int) $db->affected_rows(true);
	if (!empty($state['started']) && empty($state['shared'])) {
		$datecol = $db->query("SELECT date_c FROM ".MAIN_DB_PREFIX."ecm_files WHERE 1 = 0") ? 'date_c' : 'date_creation';
		$resql = $db->query("SELECT rowid, filepath FROM ".MAIN_DB_PREFIX."ecm_files WHERE ".$datecol." >= '".$db->idate((int) $state['started'])."' AND entity = ".((int) $conf->entity));
		while ($resql && ($obj = $db->fetch_object($resql))) {
			if (!is_dir(DOL_DATA_ROOT.'/'.$obj->filepath)) {
				$db->query("DELETE FROM ".MAIN_DB_PREFIX."ecm_files WHERE rowid = ".((int) $obj->rowid));
				$necm++;
			}
		}
	}
	if ($necm) {
		$out[] = 'index rows of test documents removed: '.$necm;
	}

	// Constants changed by the tests, back to their value.
	foreach ($state['consts'] as $name => $old) {
		if ($old === null) {
			dolibarr_del_const($db, $name, $conf->entity);
		} else {
			dolibarr_set_const($db, $name, $old, 'chaine', 0, '', $conf->entity);
		}
		$out[] = 'const '.$name.' restored';
	}
	$db->query("DELETE FROM ".MAIN_DB_PREFIX."const WHERE name LIKE 'EMAPIEXT\\_ENDPOINT\\_%'");

	// Modules enabled by prepare, disabled again (emapiext included unless the instance keeps it).
	$keep = in_array('--keep-module', $argv, true);
	$map = array();
	foreach (array('modApi', 'modSociete', 'modProduct', 'modService', 'modProjet', 'modFacture', 'modPropale', 'modCommande', 'modFournisseur', 'modContrat',
		'modFicheinter', 'modExpenseReport', 'modHoliday', 'modTicket', 'modBanque', 'modEmapiext', 'modComptabilite', 'modAgenda', 'modFckeditor', 'modCategorie',
		'modStock', 'modTax', 'modUser', 'modSalaries', 'modExpedition', 'modSupplierProposal') as $class) {
		$map['MAIN_MODULE_'.strtoupper(preg_replace('/^mod/', '', $class))] = $class;
	}
	foreach (array_reverse($state['modules_enabled']) as $const) {
		if ($const === 'MAIN_MODULE_EMAPIEXT' && $keep) {
			continue;
		}
		if (!isset($map[$const])) {
			$out[] = 'module '.$const.' was enabled by the tests but is unknown to the tool: left enabled';
			continue;
		}
		$res = unActivateModule($map[$const], 0);
		$out[] = 'module '.$map[$const].' disabled'.($res ? ' ('.$res.')' : '');
	}
	if (!$keep && getDolGlobalString('MAIN_MODULE_EMAPIEXT')) {
		unActivateModule('modEmapiext', 0);
		$out[] = 'module modEmapiext disabled';
	}
	@unlink($STATE_FILE);

	// Report of what is left.
	$left = array();
	foreach (array('societe' => 'nom', 'user' => 'login', 'projet' => 'title', 'product' => 'ref') as $table => $col) {
		$resql = $db->query("SELECT COUNT(*) as n FROM ".MAIN_DB_PREFIX.$table." WHERE ".$col." LIKE '".$like."'");
		$left[$table] = (int) $db->fetch_object($resql)->n;
	}
	$resql = $db->query("SELECT COUNT(*) as n FROM ".MAIN_DB_PREFIX."const WHERE name LIKE 'EMAPIEXT%'");
	$left['const EMAPIEXT%'] = (int) $db->fetch_object($resql)->n;
	$resql = $db->query("SELECT COUNT(*) as n FROM ".MAIN_DB_PREFIX."ecm_files WHERE filename LIKE '".$like."'");
	$left['ecm_files'] = (int) $db->fetch_object($resql)->n;
	$resql = $db->query("SELECT COUNT(*) as n FROM ".MAIN_DB_PREFIX."const WHERE name = 'MAIN_MODULE_EMAPIEXT'");
	$left['module enabled'] = (int) $db->fetch_object($resql)->n;
	echo json_encode(array('actions' => $out, 'left' => $left, 'modules' => tool_modules())), "\n";
	exit(0);
}

fwrite(STDERR, "usage: php tool.php prepare [--shared] | users <socid> | const <NAME> [<value>] | abandon <id> | balance <uid> <tid> <val> | query <what> <id> | cleanup [--keep-module]\n");
exit(1);
