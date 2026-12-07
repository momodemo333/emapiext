<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    class/emapiextregistry.class.php
 * \ingroup emapiext
 * \brief   Registry of the endpoints: which ones are exposed on the installed Dolibarr.
 *
 * Single source for the API class, GET /emapiext/status and the setup page.
 * Pure PHP: the Dolibarr version and the administrator's choices are injected.
 *
 * Kinds of endpoints:
 *  - addition: missing from the core in every version, always active;
 *  - backport: in the core from a given version, active while the core lacks it;
 *  - fix:      in the core but broken, active on the broken versions only.
 */

if (!class_exists('EmapiextException')) {
	require_once __DIR__.'/emapiextexception.class.php';
}

/**
 * Endpoint registry.
 */
class EmapiextRegistry
{
	const MODULE_VERSION = '1.0.1';

	const KIND_ADDITION = 'addition';
	const KIND_BACKPORT = 'backport';
	const KIND_FIX = 'fix';

	const MODE_AUTO = 'auto';
	const MODE_ON = 'on';
	const MODE_OFF = 'off';

	/** @var string Dolibarr version reduced to major.minor.patch */
	private $version;

	/** @var array<string,string> Forced mode per endpoint key ('on' / 'off'); absent = auto */
	private $overrides;

	/** @var callable|null function (string $class, string $method, string $file): bool|null */
	private $coreMethodProbe;

	/** @var array<string,array<string,mixed>> Endpoint definitions */
	private $defs;

	/**
	 * @param string               $dolibarrVersion  DOL_VERSION as is ("25.0.0-beta" accepted)
	 * @param array<string,string> $overrides        Endpoint key => 'on' | 'off' | '' (administrator's choice)
	 * @param callable|null        $coreMethodProbe  For backports: tells whether the core has the method
	 *                                               (true / false), or null when it cannot tell
	 * @param array|null           $definitions      Endpoint definitions; null for those of the module
	 */
	public function __construct($dolibarrVersion, array $overrides = array(), $coreMethodProbe = null, $definitions = null)
	{
		$this->version = self::normalizeVersion($dolibarrVersion);
		$this->defs = is_array($definitions) ? $definitions : self::definitions();
		$this->overrides = array();
		foreach ($overrides as $key => $mode) {
			$mode = strtolower(trim((string) $mode));
			if ($mode === self::MODE_ON || $mode === self::MODE_OFF) {
				$this->overrides[(string) $key] = $mode;
			}
		}
		$this->coreMethodProbe = $coreMethodProbe;
	}

	/**
	 * The endpoints of the module. Adding an endpoint = one entry here + one method in the API class.
	 *
	 * Fields of a "fix": 'broken_from' (first broken version, '' = always was) and 'fixed_in'
	 * (branch "major.minor" => first fixed version of that branch). A branch above the highest
	 * branch listed is fixed; a branch without entry below it is broken.
	 * Fields of a "backport": 'core_since' (first core version that has it), 'core_class',
	 * 'core_method', 'core_file' for the method_exists() probe.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function definitions()
	{
		$add = self::KIND_ADDITION;

		return array(
			'status' => array('method' => 'GET', 'url' => '/emapiext/status', 'kind' => $add, 'core_endpoint' => null, 'always' => true),
			'timespent.list' => array('method' => 'GET', 'url' => '/emapiext/timespent', 'kind' => $add, 'core_endpoint' => null),
			'timespent.get' => array('method' => 'GET', 'url' => '/emapiext/timespent/{id}', 'kind' => $add, 'core_endpoint' => null),
			'timespent.create' => array('method' => 'POST', 'url' => '/emapiext/timespent', 'kind' => $add, 'core_endpoint' => null),
			'timespent.update' => array('method' => 'PUT', 'url' => '/emapiext/timespent/{id}', 'kind' => $add, 'core_endpoint' => null),
			'timespent.setinvoiced' => array('method' => 'POST', 'url' => '/emapiext/timespent/{id}/setinvoiced', 'kind' => $add, 'core_endpoint' => null),
			'timespent.setnotinvoiced' => array('method' => 'POST', 'url' => '/emapiext/timespent/{id}/setnotinvoiced', 'kind' => $add, 'core_endpoint' => null),
			'timespent.setinvoiced.batch' => array('method' => 'POST', 'url' => '/emapiext/timespent/setinvoiced', 'kind' => $add, 'core_endpoint' => null),
			'timespent.setnotinvoiced.batch' => array('method' => 'POST', 'url' => '/emapiext/timespent/setnotinvoiced', 'kind' => $add, 'core_endpoint' => null),
			'documents.build' => array('method' => 'POST', 'url' => '/emapiext/documents/build', 'kind' => $add, 'core_endpoint' => null),
			'documents.attach' => array('method' => 'POST', 'url' => '/emapiext/documents/attach', 'kind' => $add, 'core_endpoint' => null),
			'holidays.types' => array('method' => 'GET', 'url' => '/emapiext/holidays/types', 'kind' => $add, 'core_endpoint' => null),
			'holidays.balances' => array('method' => 'GET', 'url' => '/emapiext/holidays/balances', 'kind' => $add, 'core_endpoint' => null),
			'users.signature' => array(
				'method' => 'PUT', 'url' => '/emapiext/users/{id}/signature', 'kind' => self::KIND_FIX,
				'core_endpoint' => 'PUT /users/{id}',
				'broken_from' => '20.0.0', 'fixed_in' => array(),
				'what' => 'Core PUT /users/{id} strips the HTML of the signature',
			),
			'tickets.delete' => array(
				'method' => 'DELETE', 'url' => '/emapiext/tickets/{id}', 'kind' => self::KIND_FIX,
				'core_endpoint' => 'DELETE /tickets/{id}',
				// Ticket::delete() calls dol_is_dir() without loading files.lib.php since 20.0.0
				// (18 and 19 do not clean the directory and work); fixed in 25.0.0 only.
				'broken_from' => '20.0.0', 'fixed_in' => array('25.0' => '25.0.0'),
				'what' => 'Core DELETE /tickets/{id} is broken',
			),
		);
	}

	/**
	 * @return string[] Endpoint keys, in the order of the documentation
	 */
	public static function keys()
	{
		return array_keys(self::definitions());
	}

	/**
	 * Name of the constant that forces an endpoint: EMAPIEXT_ENDPOINT_<KEY>, dots replaced by _.
	 *
	 * @param  string $key Endpoint key
	 * @return string
	 */
	public static function constName($key)
	{
		return 'EMAPIEXT_ENDPOINT_'.strtoupper(str_replace('.', '_', (string) $key));
	}

	/**
	 * "25.0.0-beta" => "25.0.0", "23.0" => "23.0.0", "18.0.8" => "18.0.8".
	 *
	 * @param  string $version Version string
	 * @return string major.minor.patch
	 */
	public static function normalizeVersion($version)
	{
		$m = array();
		if (!preg_match('/^\s*(\d+)(?:\.(\d+))?(?:\.(\d+))?/', (string) $version, $m)) {
			return '0.0.0';
		}
		return ((int) $m[1]).'.'.(isset($m[2]) ? (int) $m[2] : 0).'.'.(isset($m[3]) ? (int) $m[3] : 0);
	}

	/**
	 * Compare two versions on major.minor.patch, suffix ignored.
	 *
	 * @param  string $a Version
	 * @param  string $b Version
	 * @return int -1, 0 or 1
	 */
	public static function compareVersions($a, $b)
	{
		$pa = array_map('intval', explode('.', self::normalizeVersion($a)));
		$pb = array_map('intval', explode('.', self::normalizeVersion($b)));
		for ($i = 0; $i < 3; $i++) {
			if ($pa[$i] !== $pb[$i]) {
				return $pa[$i] < $pb[$i] ? -1 : 1;
			}
		}
		return 0;
	}

	/**
	 * @return string Installed Dolibarr version, major.minor.patch
	 */
	public function getVersion()
	{
		return $this->version;
	}

	/**
	 * State of one endpoint.
	 *
	 * @param  string $key Endpoint key
	 * @return array{key:string,method:string,url:string,kind:string,active:bool,mode:string,reason:string,core_endpoint:?string}
	 *
	 * @throws EmapiextException 500 when the key is unknown (a bug in the module)
	 */
	public function evaluate($key)
	{
		$defs = $this->defs;
		if (!isset($defs[$key])) {
			throw new EmapiextException(500, 'Unknown endpoint key '.$key);
		}
		$def = $defs[$key];
		$auto = $this->evaluateAuto($def);
		$mode = self::MODE_AUTO;
		$active = $auto['active'];
		$reason = $auto['reason'];

		if (empty($def['always']) && isset($this->overrides[$key])) {
			$mode = $this->overrides[$key];
			if ($mode === self::MODE_OFF) {
				$active = false;
				$reason = 'Disabled by administrator';
			} else {
				$active = true;
				$reason = 'Forced on by administrator'.($auto['active'] ? '' : ' (automatic rule: '.$auto['reason'].')');
			}
		}

		return array(
			'key' => (string) $key,
			'method' => $def['method'],
			'url' => $def['url'],
			'kind' => $def['kind'],
			'active' => (bool) $active,
			'mode' => $mode,
			'reason' => $reason,
			'core_endpoint' => $def['core_endpoint'],
		);
	}

	/**
	 * @return array<int,array<string,mixed>> State of every endpoint
	 */
	public function all()
	{
		$out = array();
		foreach (array_keys($this->defs) as $key) {
			$out[] = $this->evaluate($key);
		}
		return $out;
	}

	/**
	 * @param  string $key Endpoint key
	 * @return bool
	 */
	public function isActive($key)
	{
		$state = $this->evaluate($key);
		return $state['active'];
	}

	/**
	 * Refuse with 501 when the endpoint is not exposed.
	 *
	 * @param  string $key Endpoint key
	 * @return void
	 *
	 * @throws EmapiextException 501
	 */
	public function assertActive($key)
	{
		$state = $this->evaluate($key);
		if (!$state['active']) {
			throw new EmapiextException(501, $this->inactiveMessage($state));
		}
	}

	/**
	 * Message of the 501 answer.
	 *
	 * @param  array<string,mixed> $state Result of evaluate()
	 * @return string
	 */
	public function inactiveMessage(array $state)
	{
		if ($state['mode'] === self::MODE_OFF) {
			return 'Disabled by administrator';
		}
		return 'Not exposed on Dolibarr '.$this->version.': '.$state['reason'];
	}

	/**
	 * Automatic rule of an endpoint.
	 *
	 * @param  array<string,mixed> $def Definition
	 * @return array{active:bool,reason:string}
	 */
	private function evaluateAuto(array $def)
	{
		if ($def['kind'] === self::KIND_ADDITION) {
			return array('active' => true, 'reason' => 'Not available in the Dolibarr core');
		}

		if ($def['kind'] === self::KIND_BACKPORT) {
			$has = null;
			if ($this->coreMethodProbe !== null && !empty($def['core_class']) && !empty($def['core_method'])) {
				$has = call_user_func($this->coreMethodProbe, $def['core_class'], $def['core_method'], isset($def['core_file']) ? $def['core_file'] : '');
			}
			if ($has === null) {
				$has = self::compareVersions($this->version, $def['core_since']) >= 0;
			}
			if ($has) {
				return array('active' => false, 'reason' => 'available in core, use '.$def['core_endpoint']);
			}
			return array('active' => true, 'reason' => 'In the Dolibarr core from '.$def['core_since'].' only');
		}

		// fix
		$what = isset($def['what']) ? $def['what'] : 'Core '.$def['core_endpoint'].' is broken';
		$brokenFrom = isset($def['broken_from']) ? (string) $def['broken_from'] : '';
		$fixedIn = isset($def['fixed_in']) && is_array($def['fixed_in']) ? $def['fixed_in'] : array();

		if ($brokenFrom !== '' && self::compareVersions($this->version, $brokenFrom) < 0) {
			return array('active' => false, 'reason' => 'not needed before '.$brokenFrom.', use '.$def['core_endpoint']);
		}

		$parts = explode('.', $this->version);
		$branch = $parts[0].'.'.$parts[1];
		$highest = '';
		foreach (array_keys($fixedIn) as $b) {
			if ($highest === '' || self::compareVersions($b.'.0', $highest.'.0') > 0) {
				$highest = (string) $b;
			}
		}

		$fixed = false;
		if (isset($fixedIn[$branch])) {
			$fixed = self::compareVersions($this->version, $fixedIn[$branch]) >= 0;
		} elseif ($highest !== '' && self::compareVersions($branch.'.0', $highest.'.0') > 0) {
			$fixed = true;
		}
		if ($fixed) {
			return array('active' => false, 'reason' => 'fixed in core, use '.$def['core_endpoint']);
		}

		if ($highest !== '') {
			$until = isset($fixedIn[$branch]) ? $fixedIn[$branch] : $fixedIn[$highest];
			return array('active' => true, 'reason' => $what.' before '.$until);
		}
		return array('active' => true, 'reason' => $what.($brokenFrom !== '' ? ' from '.$brokenFrom : '').' (not fixed to date)');
	}
}
