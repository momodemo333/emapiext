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
 * \file    class/emapiextholidays.class.php
 * \ingroup emapiext
 * \brief   Leave: types and balances, read only.
 */

require_once DOL_DOCUMENT_ROOT.'/holiday/class/holiday.class.php';
dol_include_once('/emapiext/class/emapiextexception.class.php');
dol_include_once('/emapiext/class/emapiextvalidator.class.php');

/**
 * Leave service (read only).
 */
class EmapiextHolidays
{
	/** @var DoliDB */
	private $db;

	/** @var User */
	private $user;

	/**
	 * @param DoliDB $db   Database handler
	 * @param User   $user User of the API call
	 */
	public function __construct($db, $user)
	{
		$this->db = $db;
		$this->user = $user;
	}

	/**
	 * Leave types, as Holiday::getTypes() of the installed version returns them.
	 *
	 * @param  mixed $active '1' (default), '0' or '-1' for all
	 * @return array<int,array<string,mixed>>
	 *
	 * @throws EmapiextException 400
	 */
	public function types($active)
	{
		if ($active === null || $active === '') {
			$active = '1';
		}
		if (!in_array((string) $active, array('1', '0', '-1'), true)) {
			throw new EmapiextException(400, 'active must be 1, 0 or -1');
		}
		$active = (int) $active;

		$out = array();
		// getTypes() does not return the "active" column: read each state separately.
		foreach (($active === -1 ? array(1, 0) : array($active)) as $state) {
			foreach ($this->coreTypes($state) as $type) {
				$out[] = array(
					'id' => (int) $type['rowid'],
					'code' => isset($type['code']) ? (string) $type['code'] : null,
					'label' => isset($type['label']) ? (string) $type['label'] : null,
					'affect' => isset($type['affect']) ? (int) $type['affect'] : null,
					'delay' => isset($type['delay']) ? (int) $type['delay'] : null,
					'new_by_month' => isset($type['newbymonth']) ? (float) $type['newbymonth'] : null,
					'active' => $state,
				);
			}
		}
		return $out;
	}

	/**
	 * Leave balances, with the visibility of the balances screen: one's own and one's
	 * subordinates', everybody's with holiday/readall.
	 *
	 * @param  mixed $userId User id, or '' for every user in scope
	 * @param  mixed $typeId Leave type id, or '' for every type that holds a balance
	 * @return array<int,array<string,mixed>>
	 *
	 * @throws EmapiextException 400, 403, 500
	 */
	public function balances($userId, $typeId)
	{
		$userId = EmapiextValidator::optionalId($userId, 'user_id');
		$typeId = EmapiextValidator::optionalId($typeId, 'type_id');

		if (!empty($this->user->socid)) {
			$this->refuse('External users have no access to leave balances');
		}

		// Types that hold a balance (affect = 1), active or not.
		$types = array();
		foreach (array(1, 0) as $state) {
			foreach ($this->coreTypes($state, 1) as $type) {
				$types[(int) $type['rowid']] = isset($type['code']) ? (string) $type['code'] : '';
			}
		}
		if ($typeId !== null) {
			if (!isset($types[$typeId])) {
				throw new EmapiextException(400, 'type_id '.$typeId.' is not a leave type that holds a balance');
			}
			$types = array($typeId => $types[$typeId]);
		}

		$readAll = $this->user->hasRight('holiday', 'readall');
		$scope = array();
		if (!$readAll) {
			$scope = array_map('intval', $this->user->getAllChildIds(1));
			if (!in_array((int) $this->user->id, $scope, true)) {
				$scope[] = (int) $this->user->id;
			}
		}

		if ($userId !== null) {
			if (!$readAll && !in_array($userId, $scope, true)) {
				$this->refuse('Leave balances of user '.$userId.' are not visible for login '.$this->user->login);
			}
			$users = $this->existingUsers(array($userId), false);
			if (empty($users)) {
				throw new EmapiextException(400, 'user_id '.$userId.' does not exist');
			}
		} else {
			$users = $this->existingUsers($readAll ? null : $scope, true);
		}
		if (empty($users) || empty($types)) {
			return array();
		}

		$balances = array();
		$sql = "SELECT fk_user, fk_type, nb_holiday FROM ".MAIN_DB_PREFIX."holiday_users";
		$sql .= " WHERE fk_user IN (".implode(',', $users).") AND fk_type IN (".implode(',', array_keys($types)).")";
		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog('[EMAPIEXT] holidays.balances database error: '.$this->db->lasterror(), LOG_ERR);
			throw new EmapiextException(500, 'Error when reading leave balances: database error, see the Dolibarr log');
		}
		while ($obj = $this->db->fetch_object($resql)) {
			$balances[(int) $obj->fk_user.'-'.(int) $obj->fk_type] = (float) $obj->nb_holiday;
		}
		$this->db->free($resql);

		$out = array();
		foreach ($users as $uid) {
			foreach ($types as $tid => $code) {
				$out[] = array(
					'user_id' => (int) $uid,
					'type_id' => (int) $tid,
					'type_code' => $code,
					'balance' => isset($balances[$uid.'-'.$tid]) ? $balances[$uid.'-'.$tid] : 0.0,
				);
			}
		}
		return $out;
	}

	/**
	 * @param  int $active 1 or 0
	 * @param  int $affect -1 for all, 1 for the types that hold a balance
	 * @return array<int,array<string,mixed>>
	 */
	private function coreTypes($active, $affect = -1)
	{
		$holiday = new Holiday($this->db);
		$types = $holiday->getTypes((int) $active, (int) $affect);

		return is_array($types) ? $types : array();
	}

	/**
	 * User ids that exist in the entities the caller may see.
	 *
	 * @param  int[]|null $ids        Ids to keep, null for all
	 * @param  bool       $activeOnly Only enabled users
	 * @return int[]
	 *
	 * @throws EmapiextException 500
	 */
	private function existingUsers($ids, $activeOnly)
	{
		if (is_array($ids) && empty($ids)) {
			return array();
		}
		$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."user WHERE entity IN (".getEntity('user').")";
		if (is_array($ids)) {
			$sql .= " AND rowid IN (".implode(',', array_map('intval', $ids)).")";
		}
		if ($activeOnly) {
			$sql .= " AND statut = 1";
		}
		$sql .= " ORDER BY rowid";
		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog('[EMAPIEXT] holidays database error: '.$this->db->lasterror(), LOG_ERR);
			throw new EmapiextException(500, 'Error when reading users: database error, see the Dolibarr log');
		}
		$out = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$out[] = (int) $obj->rowid;
		}
		$this->db->free($resql);

		return $out;
	}

	/**
	 * @param  string $message Message
	 * @return void
	 *
	 * @throws EmapiextException 403
	 */
	private function refuse($message)
	{
		dol_syslog('[EMAPIEXT] holidays.balances refused (403) login='.$this->user->login.': '.$message, LOG_WARNING);
		throw new EmapiextException(403, $message);
	}
}
