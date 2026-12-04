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
 * \file    lib/emapiext.lib.php
 * \ingroup emapiext
 * \brief   Shared helpers: registry of the installation, tabs of the setup pages.
 */

dol_include_once('/emapiext/class/emapiextregistry.class.php');

/**
 * Registry for this installation: Dolibarr version + the administrator's choices
 * (constants EMAPIEXT_ENDPOINT_<KEY> = on | off | empty for automatic).
 *
 * @return EmapiextRegistry
 */
function emapiext_registry()
{
	$overrides = array();
	foreach (EmapiextRegistry::keys() as $key) {
		$overrides[$key] = getDolGlobalString(EmapiextRegistry::constName($key));
	}
	return new EmapiextRegistry(DOL_VERSION, $overrides, 'emapiext_core_has_method');
}

/**
 * Tells whether a core API class has a method (used by "backport" endpoints).
 *
 * @param  string $class  Core API class
 * @param  string $method Method name
 * @param  string $file   File of the class, relative to the Dolibarr root
 * @return bool|null Null when the class cannot be loaded: the registry then falls back on the version
 */
function emapiext_core_has_method($class, $method, $file)
{
	if (!class_exists($class, false)) {
		if ($file === '' || !is_readable(DOL_DOCUMENT_ROOT.$file)) {
			return null;
		}
		include_once DOL_DOCUMENT_ROOT.$file;
	}
	if (!class_exists($class, false)) {
		return null;
	}
	return method_exists($class, $method);
}

/**
 * @return array<int,array<int,string>> Tabs of the setup pages
 */
function emapiext_admin_prepare_head()
{
	global $langs;

	$langs->load('emapiext@emapiext');
	$head = array();
	$head[] = array(dol_buildpath('/emapiext/admin/setup.php', 1), $langs->trans('EmapiextEndpoints'), 'settings');
	$head[] = array(dol_buildpath('/emapiext/admin/about.php', 1), $langs->trans('About'), 'about');

	return $head;
}
