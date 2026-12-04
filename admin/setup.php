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
 * \file    admin/setup.php
 * \ingroup emapiext
 * \brief   State of each endpoint on this Dolibarr, and forcing on / off.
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

$action = GETPOST('action', 'aZ09');

/*
 * Actions
 */

if ($action === 'update') {
	$error = 0;
	$db->begin();
	foreach (EmapiextRegistry::definitions() as $key => $def) {
		if (!empty($def['always'])) {
			continue;
		}
		$const = EmapiextRegistry::constName($key);
		$mode = GETPOST('mode_'.str_replace('.', '_', $key), 'aZ09');
		if ($mode === EmapiextRegistry::MODE_ON || $mode === EmapiextRegistry::MODE_OFF) {
			$result = dolibarr_set_const($db, $const, $mode, 'chaine', 0, '', $conf->entity);
		} else {
			$result = dolibarr_del_const($db, $const, $conf->entity);
		}
		if ($result < 0) {
			$error++;
		}
	}
	if ($error) {
		$db->rollback();
		setEventMessages($langs->trans('Error'), null, 'errors');
	} else {
		$db->commit();
		setEventMessages($langs->trans('SetupSaved'), null, 'mesgs');
	}
	header('Location: '.$_SERVER['PHP_SELF']);
	exit;
}

/*
 * View
 */

$registry = emapiext_registry();

llxHeader('', $langs->trans('EmapiextSetup'), '', '', 0, 0, '', '', '', 'mod-emapiext page-admin');
print load_fiche_titre($langs->trans('EmapiextSetup'), '<a href="'.DOL_URL_ROOT.'/admin/modules.php">'.$langs->trans('BackToModuleList').'</a>', 'title_setup');
print dol_get_fiche_head(emapiext_admin_prepare_head(), 'settings', '', -1, 'fa-plug');

print '<span class="opacitymedium">'.$langs->trans('EmapiextSetupIntro', dol_escape_htmltag($registry->getVersion())).'</span><br><br>';
if (!isModEnabled('api')) {
	print info_admin($langs->trans('EmapiextApiModuleDisabled'), 0, 0, 'warning');
}

print '<form method="POST" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="update">';

print '<div class="div-table-responsive-no-min">';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td>'.$langs->trans('EmapiextColKey').'</td>';
print '<td>'.$langs->trans('EmapiextColUrl').'</td>';
print '<td>'.$langs->trans('Type').'</td>';
print '<td class="center">'.$langs->trans('Status').'</td>';
print '<td>'.$langs->trans('EmapiextColReason').'</td>';
print '<td>'.$langs->trans('EmapiextColCore').'</td>';
print '<td>'.$langs->trans('EmapiextColMode').'</td>';
print '</tr>';

$defs = EmapiextRegistry::definitions();
foreach ($registry->all() as $state) {
	$key = $state['key'];
	print '<tr class="oddeven">';
	print '<td><span class="bold">'.dol_escape_htmltag($key).'</span></td>';
	print '<td><code>'.dol_escape_htmltag($state['method'].' '.$state['url']).'</code></td>';
	print '<td>'.$langs->trans('EmapiextKind_'.$state['kind']).'</td>';
	print '<td class="center">';
	if ($state['active']) {
		print '<span class="badge badge-status4 badge-status">'.$langs->trans('EmapiextActive').'</span>';
	} else {
		print '<span class="badge badge-status8 badge-status">'.$langs->trans('EmapiextInactive').' (501)</span>';
	}
	print '</td>';
	print '<td>'.dol_escape_htmltag($state['reason']).'</td>';
	print '<td>'.($state['core_endpoint'] !== null ? '<code>'.dol_escape_htmltag($state['core_endpoint']).'</code>' : '').'</td>';
	print '<td>';
	if (!empty($defs[$key]['always'])) {
		print '<span class="opacitymedium">'.$langs->trans('EmapiextAlwaysOn').'</span>';
	} else {
		print '<select class="flat minwidth100" name="mode_'.dol_escape_htmltag(str_replace('.', '_', $key)).'">';
		foreach (array(EmapiextRegistry::MODE_AUTO, EmapiextRegistry::MODE_ON, EmapiextRegistry::MODE_OFF) as $mode) {
			print '<option value="'.$mode.'"'.($state['mode'] === $mode ? ' selected' : '').'>'.$langs->trans('EmapiextMode_'.$mode).'</option>';
		}
		print '</select>';
	}
	print '</td>';
	print '</tr>';
}
print '</table>';
print '</div>';

print '<div class="center"><input type="submit" class="button button-save" value="'.$langs->trans('Save').'"></div>';
print '</form>';

print '<br><span class="opacitymedium">'.$langs->trans('EmapiextSetupHelp').'</span>';

print dol_get_fiche_end();
llxFooter();
$db->close();
