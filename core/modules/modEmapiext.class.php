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
 * \defgroup emapiext Module emapiext
 * \brief    emAPI Extended: REST endpoints missing from, or broken in, the Dolibarr core API.
 *
 * \file     core/modules/modEmapiext.class.php
 * \ingroup  emapiext
 * \brief    Descriptor of module emapiext.
 */

include_once DOL_DOCUMENT_ROOT.'/core/modules/DolibarrModules.class.php';

/**
 * Descriptor of module emapiext
 */
class modEmapiext extends DolibarrModules
{
	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		global $conf;

		$this->db = $db;

		$this->numero = 491418;
		$this->rights_class = 'emapiext';
		$this->family = 'technic';
		$this->module_position = '91';
		$this->name = preg_replace('/^mod/i', '', get_class($this));
		$this->description = 'emAPI Extended — extended REST API: time spent, documents, leave, and fixes of core endpoints';
		$this->descriptionlong = 'Adds to the Dolibarr REST API the endpoints that are missing or broken in the core, under /emapiext/: time spent on tasks (list, create, update, link to an invoice), documents by element and id (generate the PDF, attach a file), leave types and balances, HTML signature of a user, deletion of a ticket. Each endpoint is exposed only on the Dolibarr versions that need it. Nothing in the core is modified.';
		$this->editor_name = 'E-dem SRL';
		$this->editor_url = 'https://www.e-dem.com';

		$this->version = '1.0.0';
		$this->const_name = 'MAIN_MODULE_'.strtoupper($this->name);
		$this->picto = 'fa-plug';

		$this->module_parts = array();
		$this->dirs = array();
		$this->config_page_url = array('setup.php@emapiext');

		$this->hidden = false;
		$this->depends = array('modApi');
		$this->requiredby = array();
		$this->conflictwith = array();
		$this->langfiles = array('emapiext@emapiext');

		$this->phpmin = array(7, 4);
		$this->need_dolibarr_version = array(18, 0);

		// No setting is created at activation. An administrator may force an endpoint on or off
		// from the setup page (constants EMAPIEXT_ENDPOINT_<KEY>).
		$this->const = array();

		if (!isset($conf->emapiext) || !isset($conf->emapiext->enabled)) {
			$conf->emapiext = new stdClass();
			$conf->emapiext->enabled = 0;
		}

		$this->tabs = array();
		$this->dictionaries = array();
		$this->boxes = array();
		$this->cronjobs = array();

		// No right of its own: every endpoint applies the rights of the core screens.
		$this->rights = array();
		$this->menu = array();
	}

	/**
	 * Called when the module is enabled. The module has no table.
	 *
	 * @param string $options Options when enabling module ('', 'noboxes')
	 * @return int 1 if OK, 0 if KO
	 */
	public function init($options = '')
	{
		return $this->_init(array(), $options);
	}

	/**
	 * Called when the module is disabled. Settings are kept.
	 *
	 * @param string $options Options when disabling module
	 * @return int 1 if OK, 0 if KO
	 */
	public function remove($options = '')
	{
		return $this->_remove(array(), $options);
	}
}
