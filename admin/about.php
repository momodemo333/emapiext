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
 * \file    admin/about.php
 * \ingroup emapiext
 * \brief   About emapiext: version, licence, sources.
 */

$res = 0;
if (!$res && file_exists('../../main.inc.php')) {
	$res = @include '../../main.inc.php';
}
if (!$res && file_exists('../../../main.inc.php')) {
	$res = @include '../../../main.inc.php';
}
if (!$res) {
	die('Include of main fails');
}
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
dol_include_once('/emapiext/lib/emapiext.lib.php');

$langs->loadLangs(array('admin', 'emapiext@emapiext'));
if (!$user->admin) {
	accessforbidden();
}

llxHeader('', $langs->trans('EmapiextSetup'), '', '', 0, 0, '', '', '', 'mod-emapiext page-about');
print load_fiche_titre($langs->trans('EmapiextSetup'), '<a href="'.DOL_URL_ROOT.'/admin/modules.php">'.$langs->trans('BackToModuleList').'</a>', 'title_setup');
print dol_get_fiche_head(emapiext_admin_prepare_head(), 'about', '', -1, 'fa-plug');
print '<h3>emAPI Extended '.dol_escape_htmltag(EmapiextRegistry::MODULE_VERSION).'</h3>';
print '<p>'.$langs->trans('EmapiextAboutText').'</p>';
print '<p>'.$langs->trans('EmapiextAboutExplorer', DOL_URL_ROOT.'/api/index.php/explorer').'</p>';
print '<p><a href="https://github.com/momodemo333/emapiext" target="_blank" rel="noopener">github.com/momodemo333/emapiext</a> — GPL v3 — <a href="https://www.e-dem.com" target="_blank" rel="noopener">E-dem</a></p>';
print dol_get_fiche_end();
llxFooter();
$db->close();
