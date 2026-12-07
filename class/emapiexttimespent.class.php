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
 * \file    class/emapiexttimespent.class.php
 * \ingroup emapiext
 * \brief   Time spent on tasks: list, read, create, update, link to / unlink from an invoice.
 *
 * A line is always reached through its task and its project: the project gives the entity
 * and the third party (TimeSpent itself is not managed by entity in the core).
 * Writes go through Task::addTimeSpent(), Task::updateTimeSpent() and TimeSpent::update(),
 * so the core triggers are kept. Errors are EmapiextException with an HTTP code.
 */

require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';
require_once DOL_DOCUMENT_ROOT.'/projet/class/task.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/timespent.class.php';
dol_include_once('/emapiext/class/emapiextexception.class.php');
dol_include_once('/emapiext/class/emapiextvalidator.class.php');

/**
 * Time spent service.
 */
class EmapiextTimespent
{
	/** Status of an abandoned (cancelled) invoice, Facture::STATUS_ABANDONED */
	const INVOICE_STATUS_ABANDONED = 3;

	/** @var DoliDB */
	private $db;

	/** @var User */
	private $user;

	/** @var callable function (string $resource, int $id): bool, the access check of the API */
	private $accessChecker;

	/** @var array<int,bool> Result of projectAllowed() by project id, for the duration of the call */
	private $projectAccess = array();

	/**
	 * @param DoliDB   $db            Database handler
	 * @param User     $user          User of the API call
	 * @param callable $accessChecker function (string $resource, int $id): bool
	 */
	public function __construct($db, $user, $accessChecker)
	{
		$this->db = $db;
		$this->user = $user;
		$this->accessChecker = $accessChecker;
	}

	/**
	 * List time spent lines.
	 *
	 * @param  array<string,mixed> $filters project_id, task_id, user_id, invoiced, date_start, date_end, limit, page
	 * @return array<int,array<string,mixed>>
	 *
	 * @throws EmapiextException 400, 403, 500
	 */
	public function listLines(array $filters)
	{
		$projectId = EmapiextValidator::optionalId(isset($filters['project_id']) ? $filters['project_id'] : null, 'project_id');
		$taskId = EmapiextValidator::optionalId(isset($filters['task_id']) ? $filters['task_id'] : null, 'task_id');
		$userId = EmapiextValidator::optionalId(isset($filters['user_id']) ? $filters['user_id'] : null, 'user_id');
		$invoiced = null;
		if (isset($filters['invoiced']) && $filters['invoiced'] !== '') {
			if (!in_array((string) $filters['invoiced'], array('0', '1'), true)) {
				throw new EmapiextException(400, 'invoiced must be 0 (not invoiced) or 1 (invoiced)');
			}
			$invoiced = (int) $filters['invoiced'];
		}
		$dateStart = EmapiextValidator::dayFilter(isset($filters['date_start']) ? $filters['date_start'] : null, 'date_start');
		$dateEnd = EmapiextValidator::dayFilter(isset($filters['date_end']) ? $filters['date_end'] : null, 'date_end');
		$paging = EmapiextValidator::paging(isset($filters['limit']) ? $filters['limit'] : null, isset($filters['page']) ? $filters['page'] : null);

		if ($projectId !== null && !$this->projectExists($projectId)) {
			return array();
		}
		if ($projectId !== null && !$this->projectAllowed($projectId)) {
			$this->refuse(403, 'timespent.list', 'Access to project '.$projectId.' not allowed for login '.$this->user->login);
		}

		$sql = $this->selectSql();
		$sql .= " WHERE t.elementtype = 'task'";
		$sql .= " AND p.entity IN (".getEntity('project').")";

		// Same restriction as the project list of the interface.
		$socid = !empty($this->user->socid) ? (int) $this->user->socid : 0;
		if (!$this->user->hasRight('projet', 'all', 'lire')) {
			$project = new Project($this->db);
			$allowed = $project->getProjectsAuthorizedForUser($this->user, 0, 1, $socid);
			$ids = array();
			foreach (explode(',', (string) $allowed) as $one) {
				if ((int) $one > 0) {
					$ids[] = (int) $one;
				}
			}
			if (empty($ids)) {
				return array();
			}
			$sql .= " AND p.rowid IN (".implode(',', $ids).")";
		}
		if ($socid > 0) {
			$sql .= " AND p.fk_soc = ".$socid;
		}

		if ($projectId !== null) {
			$sql .= " AND p.rowid = ".((int) $projectId);
		}
		if ($taskId !== null) {
			$sql .= " AND t.fk_element = ".((int) $taskId);
		}
		if ($userId !== null) {
			$sql .= " AND t.fk_user = ".((int) $userId);
		}
		if ($invoiced === 0) {
			$sql .= " AND (t.invoice_id IS NULL OR t.invoice_id = 0)";
		} elseif ($invoiced === 1) {
			$sql .= " AND t.invoice_id > 0";
		}
		if ($dateStart !== null) {
			$sql .= " AND t.element_date >= '".$this->db->escape($dateStart)."'";
		}
		if ($dateEnd !== null) {
			$sql .= " AND t.element_date <= '".$this->db->escape($dateEnd)."'";
		}
		$sql .= " ORDER BY t.element_date DESC, t.rowid DESC";
		$sql .= $this->db->plimit($paging['limit'], $paging['limit'] * $paging['page']);

		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog('[EMAPIEXT] timespent.list database error: '.$this->db->lasterror(), LOG_ERR);
			throw new EmapiextException(500, 'Error when listing time spent: database error, see the Dolibarr log');
		}
		$out = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$out[] = $this->rowToArray($obj);
		}
		$this->db->free($resql);

		return $out;
	}

	/**
	 * Read one line.
	 *
	 * @param  int $id Time spent id
	 * @return array<string,mixed>
	 *
	 * @throws EmapiextException 400, 403, 404
	 */
	public function getLine($id)
	{
		$id = EmapiextValidator::id($id, 'id');
		$this->loadLine($id, 'timespent.get');

		return $this->lineToArray($id);
	}

	/**
	 * Create a line on a task.
	 *
	 * @param  array<string,mixed> $data task_id, date, duration, with_hour, user_id, note, product_id, progress
	 * @return array<string,mixed> Created line
	 *
	 * @throws EmapiextException 400, 403, 404, 500
	 */
	public function create(array $data)
	{
		$taskId = EmapiextValidator::id(isset($data['task_id']) ? $data['task_id'] : null, 'task_id');
		$parsed = $this->toTimestamp(isset($data['date']) ? $data['date'] : '', array_key_exists('with_hour', $data) ? $data['with_hour'] : null);
		$duration = EmapiextValidator::duration(isset($data['duration']) ? $data['duration'] : null);
		$progress = null;
		if (isset($data['progress']) && $data['progress'] !== '') {
			$progress = EmapiextValidator::progress($data['progress']);
		}
		$userId = (int) $this->user->id;
		if (isset($data['user_id']) && $data['user_id'] !== '' && $data['user_id'] !== 0 && $data['user_id'] !== '0') {
			$userId = $this->checkUser($data['user_id']);
		}

		$task = new Task($this->db);
		if ($task->fetch($taskId) <= 0) {
			throw new EmapiextException(404, 'Task not found');
		}
		if (!$this->projectExists((int) $task->fk_project)) {
			throw new EmapiextException(404, 'Task not found');
		}
		if (!$this->projectAllowed((int) $task->fk_project)) {
			$this->refuse(403, 'timespent.create', 'Access not allowed for login '.$this->user->login);
		}
		$productId = $this->checkProduct(isset($data['product_id']) ? $data['product_id'] : null);

		$task->timespent_date = $parsed['timestamp'];
		$task->timespent_datehour = $parsed['timestamp'];
		$task->timespent_withhour = $parsed['with_hour'];
		$task->timespent_duration = $duration;
		$task->timespent_fk_user = $userId;
		$task->timespent_note = $this->cleanNote(isset($data['note']) ? $data['note'] : '');
		$task->timespent_fk_product = $productId;
		if ($progress !== null) {
			$task->progress = $progress;
		}

		$result = $task->addTimeSpent($this->user);
		if ($result <= 0) {
			throw new EmapiextException(500, 'Error when adding time spent: '.$this->objectError($task));
		}
		$id = (int) $task->timespent_id;
		dol_syslog('[EMAPIEXT] timespent.create login='.$this->user->login.' id='.$id.' task='.$taskId, LOG_INFO);

		return $this->lineToArray($id);
	}

	/**
	 * Update a line: only the fields sent change, the invoice link is never touched.
	 *
	 * @param  int                 $id   Time spent id
	 * @param  array<string,mixed> $data date, with_hour, duration, note, product_id, user_id
	 * @return array<string,mixed> Updated line
	 *
	 * @throws EmapiextException 400, 403, 404, 409, 500
	 */
	public function update($id, array $data)
	{
		$id = EmapiextValidator::id($id, 'id');
		$row = $this->loadLine($id, 'timespent.update');

		if (!empty($row->invoice_id)) {
			$this->refuse(409, 'timespent.update', 'Time spent line '.$id.' is already invoiced (invoice id '.((int) $row->invoice_id).'); it cannot be modified');
		}

		$task = $this->fetchLineTask($id);

		$changed = array();
		if (array_key_exists('date', $data) || array_key_exists('with_hour', $data)) {
			if (!array_key_exists('date', $data)) {
				// Only the hour mode changes: keep the stored day (and hour when switching on).
				$withHour = EmapiextValidator::flag($data['with_hour'], 'with_hour');
				$current = dol_print_date($task->timespent_datehour ? $task->timespent_datehour : $task->timespent_date, $withHour ? '%Y-%m-%d %H:%M:%S' : '%Y-%m-%d', 'tzserver');
				$parsed = $this->toTimestamp($current, $withHour);
			} else {
				$parsed = $this->toTimestamp($data['date'], array_key_exists('with_hour', $data) ? $data['with_hour'] : null);
			}
			$task->timespent_date = $parsed['timestamp'];
			$task->timespent_datehour = $parsed['timestamp'];
			$task->timespent_withhour = $parsed['with_hour'];
			$changed[] = 'date';
		} else {
			// Task::updateTimeSpent() replaces the date-hour by the date when they differ, and
			// fetchTimeSpent() loads the day at midnight: without this a date-only line stored at
			// 12:00, or the hour of a line, would be rewritten to 00:00 by any update.
			if (!empty($task->timespent_datehour)) {
				$task->timespent_date = $task->timespent_datehour;
			}
		}
		$task->timespent_old_duration = $task->timespent_duration;
		if (array_key_exists('duration', $data)) {
			$task->timespent_duration = EmapiextValidator::duration($data['duration']);
			$changed[] = 'duration';
		}
		if (array_key_exists('note', $data)) {
			$task->timespent_note = $this->cleanNote($data['note']);
			$changed[] = 'note';
		}
		if (array_key_exists('product_id', $data)) {
			$task->timespent_fk_product = $this->checkProduct($data['product_id']);
			$changed[] = 'product_id';
		}
		if (array_key_exists('user_id', $data)) {
			$task->timespent_fk_user = $this->checkUser($data['user_id']);
			$changed[] = 'user_id';
		}
		if (empty($changed)) {
			throw new EmapiextException(400, 'Nothing to update: send at least one of date, with_hour, duration, note, product_id, user_id');
		}

		// Task::fetchTimeSpent() does not load the invoice link, while updateTimeSpent()
		// writes it back: carry it over explicitly so it can never be cleared here.
		$task->timespent_invoiceid = $row->invoice_id !== null ? (int) $row->invoice_id : null;
		$task->timespent_invoicelineid = $row->invoice_line_id !== null ? (int) $row->invoice_line_id : null;

		$result = $task->updateTimeSpent($this->user);
		if ($result <= 0) {
			throw new EmapiextException(500, 'Error when updating time spent: '.$this->objectError($task));
		}
		dol_syslog('[EMAPIEXT] timespent.update login='.$this->user->login.' id='.$id.' fields='.implode(',', $changed), LOG_INFO);

		return $this->lineToArray($id);
	}

	/**
	 * Link one line to an invoice.
	 *
	 * @param  int                 $id   Time spent id
	 * @param  array<string,mixed> $data invoice_id, invoice_line_id, force
	 * @return array<string,mixed> The line
	 *
	 * @throws EmapiextException 400, 403, 404, 409, 500
	 */
	public function setInvoiced($id, array $data)
	{
		$id = EmapiextValidator::id($id, 'id');
		$target = $this->readInvoiceTarget($data);
		$row = $this->loadLine($id, 'timespent.setinvoiced');
		$invoice = $this->checkInvoice($target, 'timespent.setinvoiced');
		$this->linkLine($row, $invoice, $target, 'timespent.setinvoiced');

		return $this->lineToArray($id);
	}

	/**
	 * Unlink one line from its invoice. A line that is not linked is left as is.
	 *
	 * @param  int $id Time spent id
	 * @return array<string,mixed> The line
	 *
	 * @throws EmapiextException 400, 403, 404, 500
	 */
	public function setNotInvoiced($id)
	{
		$id = EmapiextValidator::id($id, 'id');
		$row = $this->loadLine($id, 'timespent.setnotinvoiced');
		$this->unlinkLine($row, 'timespent.setnotinvoiced');

		return $this->lineToArray($id);
	}

	/**
	 * Link several lines to an invoice, all or nothing.
	 *
	 * @param  array<string,mixed> $data ids, invoice_id, invoice_line_id, force
	 * @return array{count:int,lines:array<int,array<string,mixed>>}
	 *
	 * @throws EmapiextException 400, 403, 404, 409, 500
	 */
	public function setInvoicedBatch(array $data)
	{
		$ids = EmapiextValidator::idList(isset($data['ids']) ? $data['ids'] : null);
		$target = $this->readInvoiceTarget($data);
		$key = 'timespent.setinvoiced.batch';

		$this->db->begin();
		try {
			// Same order as the single call: the lines must exist before the invoice is examined.
			$rows = array();
			foreach ($ids as $id) {
				$rows[$id] = $this->loadLineInBatch($id, $key);
			}
			$invoice = $this->checkInvoice($target, $key);
			foreach ($ids as $id) {
				try {
					$this->linkLine($rows[$id], $invoice, $target, $key);
				} catch (EmapiextException $e) {
					throw new EmapiextException($e->getHttpCode(), 'Time spent line '.$id.': '.$e->getMessage().' (nothing was changed)');
				}
			}
		} catch (EmapiextException $e) {
			$this->db->rollback();
			throw $e;
		}
		$this->db->commit();

		return $this->batchResult($ids);
	}

	/**
	 * Unlink several lines, all or nothing.
	 *
	 * @param  array<string,mixed> $data ids
	 * @return array{count:int,lines:array<int,array<string,mixed>>}
	 *
	 * @throws EmapiextException 400, 403, 404, 500
	 */
	public function setNotInvoicedBatch(array $data)
	{
		$ids = EmapiextValidator::idList(isset($data['ids']) ? $data['ids'] : null);
		$key = 'timespent.setnotinvoiced.batch';

		$this->db->begin();
		try {
			$rows = array();
			foreach ($ids as $id) {
				$rows[$id] = $this->loadLineInBatch($id, $key);
			}
			foreach ($ids as $id) {
				try {
					$this->unlinkLine($rows[$id], $key);
				} catch (EmapiextException $e) {
					throw new EmapiextException($e->getHttpCode(), 'Time spent line '.$id.': '.$e->getMessage().' (nothing was changed)');
				}
			}
		} catch (EmapiextException $e) {
			$this->db->rollback();
			throw $e;
		}
		$this->db->commit();

		return $this->batchResult($ids);
	}

	/**
	 * Read back one line as stored, in the documented shape.
	 *
	 * @param  int $id Time spent id
	 * @return array<string,mixed>
	 *
	 * @throws EmapiextException 404
	 */
	public function lineToArray($id)
	{
		$obj = $this->fetchRow((int) $id);
		if (!$obj) {
			throw new EmapiextException(404, 'Time spent line not found');
		}
		return $this->rowToArray($obj);
	}

	// ------------------------------------------------------------------ internals

	/**
	 * @return string SELECT ... FROM of a line with its task and project
	 */
	private function selectSql()
	{
		$sql = "SELECT t.rowid, t.fk_element, t.element_date, t.element_datehour, t.element_date_withhour, t.element_duration,";
		$sql .= " t.fk_user, t.fk_product, t.note, t.invoice_id, t.invoice_line_id,";
		$sql .= " pt.fk_projet, p.fk_soc, p.entity";
		$sql .= " FROM ".MAIN_DB_PREFIX."element_time as t";
		$sql .= " INNER JOIN ".MAIN_DB_PREFIX."projet_task as pt ON pt.rowid = t.fk_element";
		$sql .= " INNER JOIN ".MAIN_DB_PREFIX."projet as p ON p.rowid = pt.fk_projet";

		return $sql;
	}

	/**
	 * @param  int $id Time spent id
	 * @return object|null Row of the line, restricted to the entities the user may see
	 */
	private function fetchRow($id)
	{
		$sql = $this->selectSql();
		$sql .= " WHERE t.rowid = ".((int) $id)." AND t.elementtype = 'task'";
		$sql .= " AND p.entity IN (".getEntity('project').")";
		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog('[EMAPIEXT] timespent database error: '.$this->db->lasterror(), LOG_ERR);
			throw new EmapiextException(500, 'Error when reading time spent: database error, see the Dolibarr log');
		}
		$obj = $this->db->fetch_object($resql);
		$this->db->free($resql);

		return $obj ? $obj : null;
	}

	/**
	 * Tell whether the user may work on a project: the access rule of the core, plus
	 * the third-party restriction of an external user (the core check does not apply it
	 * to projects when the user holds the right to read all projects).
	 *
	 * @param  int  $projectId Project id
	 * @return bool
	 */
	private function projectAllowed($projectId)
	{
		$projectId = (int) $projectId;
		if (isset($this->projectAccess[$projectId])) {
			return $this->projectAccess[$projectId];
		}
		$allowed = (bool) call_user_func($this->accessChecker, 'project', $projectId);
		if ($allowed && !empty($this->user->socid)) {
			$resql = $this->db->query("SELECT fk_soc FROM ".MAIN_DB_PREFIX."projet WHERE rowid = ".$projectId);
			$obj = $resql ? $this->db->fetch_object($resql) : null;
			if (!$obj || (int) $obj->fk_soc !== (int) $this->user->socid) {
				$allowed = false;
			}
		}
		$this->projectAccess[$projectId] = $allowed;
		return $allowed;
	}

	/**
	 * The note of a line as the screens store it: plain text, HTML tags removed, line breaks kept.
	 *
	 * @param  mixed $value Value sent by the client
	 * @return string
	 *
	 * @throws EmapiextException 400
	 */
	private function cleanNote($value)
	{
		if ($value === null) {
			return '';
		}
		if (!is_string($value) && !is_int($value) && !is_float($value)) {
			throw new EmapiextException(400, 'note must be a string');
		}
		return trim(dol_string_nohtmltag((string) $value, 0));
	}

	/**
	 * Load a line and check the access to its project.
	 *
	 * @param  int    $id  Time spent id
	 * @param  string $key Endpoint key, for the log
	 * @return object Row of the line
	 *
	 * @throws EmapiextException 403, 404
	 */
	private function loadLine($id, $key)
	{
		$row = $this->fetchRow($id);
		if (!$row) {
			throw new EmapiextException(404, 'Time spent line not found');
		}
		if (!$this->projectAllowed((int) $row->fk_projet)) {
			$this->refuse(403, $key, 'Access not allowed for login '.$this->user->login);
		}
		return $row;
	}

	/**
	 * loadLine() with the id in the message.
	 *
	 * @param  int    $id  Time spent id
	 * @param  string $key Endpoint key
	 * @return object
	 *
	 * @throws EmapiextException 403, 404
	 */
	private function loadLineInBatch($id, $key)
	{
		try {
			return $this->loadLine($id, $key);
		} catch (EmapiextException $e) {
			throw new EmapiextException($e->getHttpCode(), 'Time spent line '.$id.': '.$e->getMessage().' (nothing was changed)');
		}
	}

	/**
	 * @param  int[] $ids Line ids
	 * @return array{count:int,lines:array<int,array<string,mixed>>}
	 */
	private function batchResult(array $ids)
	{
		$lines = array();
		foreach ($ids as $id) {
			$lines[] = $this->lineToArray($id);
		}
		return array('count' => count($lines), 'lines' => $lines);
	}

	/**
	 * Read invoice_id, invoice_line_id and force from a request body.
	 *
	 * @param  array<string,mixed> $data Request body
	 * @return array{invoice_id:int,invoice_line_id:?int,force:int}
	 *
	 * @throws EmapiextException 400
	 */
	private function readInvoiceTarget(array $data)
	{
		return array(
			'invoice_id' => EmapiextValidator::id(isset($data['invoice_id']) ? $data['invoice_id'] : null, 'invoice_id'),
			'invoice_line_id' => EmapiextValidator::optionalId(isset($data['invoice_line_id']) ? $data['invoice_line_id'] : null, 'invoice_line_id'),
			'force' => EmapiextValidator::flag(isset($data['force']) ? $data['force'] : 0, 'force'),
		);
	}

	/**
	 * Checks that depend on the invoice only: it exists, its line exists, it is in an entity
	 * the user may see, the user may access it, it is not abandoned, the line belongs to it.
	 *
	 * @param  array{invoice_id:int,invoice_line_id:?int,force:int} $target Target
	 * @param  string                                               $key    Endpoint key
	 * @return object Row of the invoice (rowid, entity, fk_soc, fk_statut)
	 *
	 * @throws EmapiextException 400, 403, 404, 409
	 */
	private function checkInvoice(array $target, $key)
	{
		$sql = "SELECT rowid, entity, fk_soc, fk_statut FROM ".MAIN_DB_PREFIX."facture WHERE rowid = ".((int) $target['invoice_id']);
		$resql = $this->db->query($sql);
		$invoice = $resql ? $this->db->fetch_object($resql) : null;
		if (!$invoice) {
			throw new EmapiextException(404, 'Invoice not found');
		}
		$lineInvoiceId = null;
		if ($target['invoice_line_id'] !== null) {
			$sql = "SELECT fk_facture FROM ".MAIN_DB_PREFIX."facturedet WHERE rowid = ".((int) $target['invoice_line_id']);
			$resql = $this->db->query($sql);
			$line = $resql ? $this->db->fetch_object($resql) : null;
			if (!$line) {
				throw new EmapiextException(404, 'Invoice line not found');
			}
			$lineInvoiceId = (int) $line->fk_facture;
		}

		$entities = array_map('intval', explode(',', (string) getEntity('invoice')));
		if (!in_array((int) $invoice->entity, $entities, true)) {
			$this->refuse(403, $key, 'Invoice '.$target['invoice_id'].' belongs to another entity');
		}
		if (!call_user_func($this->accessChecker, 'facture', (int) $invoice->rowid)) {
			$this->refuse(403, $key, 'Access to invoice '.$target['invoice_id'].' not allowed for login '.$this->user->login);
		}
		if ((int) $invoice->fk_statut === self::INVOICE_STATUS_ABANDONED) {
			$this->refuse(409, $key, 'Invoice '.$target['invoice_id'].' is abandoned');
		}
		if ($lineInvoiceId !== null && $lineInvoiceId !== (int) $invoice->rowid) {
			throw new EmapiextException(400, 'invoice_line_id '.$target['invoice_line_id'].' does not belong to invoice '.$target['invoice_id']);
		}

		return $invoice;
	}

	/**
	 * Link a loaded line to a checked invoice.
	 *
	 * @param  object                                               $row     Row of the line
	 * @param  object                                               $invoice Row of the invoice
	 * @param  array{invoice_id:int,invoice_line_id:?int,force:int} $target  Target
	 * @param  string                                               $key     Endpoint key
	 * @return void
	 *
	 * @throws EmapiextException 409, 500
	 */
	private function linkLine($row, $invoice, array $target, $key)
	{
		$id = (int) $row->rowid;
		$current = !empty($row->invoice_id) ? (int) $row->invoice_id : 0;
		if ($current > 0 && $current !== (int) $invoice->rowid) {
			$this->refuse(409, $key, 'Time spent line '.$id.' is already linked to invoice '.$current);
		}
		$currentLine = !empty($row->invoice_line_id) ? (int) $row->invoice_line_id : null;
		$newLine = $target['invoice_line_id'] !== null ? (int) $target['invoice_line_id'] : ($current > 0 ? $currentLine : null);
		if ($current === (int) $invoice->rowid && $newLine === $currentLine) {
			return; // Already linked as asked: nothing to write.
		}

		$projectSoc = !empty($row->fk_soc) ? (int) $row->fk_soc : 0;
		if ($projectSoc > 0 && $projectSoc !== (int) $invoice->fk_soc && !$target['force']) {
			$this->refuse(409, $key, 'Third party of invoice '.((int) $invoice->rowid).' ('.((int) $invoice->fk_soc).') differs from the third party of the project ('.$projectSoc.'); send force=1 to link anyway');
		}

		$this->writeLink($id, (int) $invoice->rowid, $newLine);
		dol_syslog('[EMAPIEXT] '.$key.' login='.$this->user->login.' id='.$id.' invoice='.((int) $invoice->rowid).' invoice_line='.($newLine === null ? 'null' : $newLine), LOG_INFO);
	}

	/**
	 * Remove the invoice link of a loaded line.
	 *
	 * @param  object $row Row of the line
	 * @param  string $key Endpoint key
	 * @return void
	 *
	 * @throws EmapiextException 500
	 */
	private function unlinkLine($row, $key)
	{
		if (empty($row->invoice_id) && empty($row->invoice_line_id)) {
			return;
		}
		// Unlinking changes the invoicing state of the line: same right as linking.
		if (!$this->user->hasRight('facture', 'creer')) {
			$this->refuse(403, $key, 'Missing permission facture/creer');
		}
		$this->writeLink((int) $row->rowid, null, null);
		dol_syslog('[EMAPIEXT] '.$key.' login='.$this->user->login.' id='.((int) $row->rowid).' was_invoice='.((int) $row->invoice_id), LOG_INFO);
	}

	/**
	 * Write the invoice link through TimeSpent::update() (TIMESPENT_MODIFY trigger kept).
	 *
	 * @param  int      $id            Time spent id
	 * @param  int|null $invoiceId     Invoice id or null
	 * @param  int|null $invoiceLineId Invoice line id or null
	 * @return void
	 *
	 * @throws EmapiextException 500
	 */
	private function writeLink($id, $invoiceId, $invoiceLineId)
	{
		$line = new TimeSpent($this->db);
		if ($line->fetch($id) <= 0) {
			throw new EmapiextException(500, 'Error when loading time spent line '.$id.': '.$this->objectError($line));
		}
		$line->invoice_id = $invoiceId;
		$line->invoice_line_id = $invoiceLineId;
		if ($line->update($this->user) <= 0) {
			throw new EmapiextException(500, 'Error when updating time spent line '.$id.': '.$this->objectError($line));
		}
	}

	/**
	 * Load the task of a line with the line fields set (as Task::fetchTimeSpent() does),
	 * the task itself included.
	 *
	 * @param  int  $id Time spent id
	 * @return Task
	 *
	 * @throws EmapiextException 404
	 */
	private function fetchLineTask($id)
	{
		$task = new Task($this->db);
		if ($task->fetchTimeSpent($id) <= 0) {
			throw new EmapiextException(404, 'Time spent line not found');
		}
		// fetchTimeSpent() only sets the line fields and $task->id: load the task itself
		// without losing them.
		$fields = array(
			'timespent_id', 'timespent_date', 'timespent_datehour', 'timespent_withhour', 'timespent_duration',
			'timespent_fk_user', 'timespent_fk_product', 'timespent_thm', 'timespent_note',
		);
		$keep = array();
		foreach ($fields as $field) {
			$keep[$field] = $task->$field;
		}
		if ($task->fetch($task->id) <= 0) {
			throw new EmapiextException(404, 'Task of the time spent line not found');
		}
		foreach ($keep as $field => $value) {
			$task->$field = $value;
		}
		return $task;
	}

	/**
	 * @param  int $projectId Project id
	 * @return bool True when the project exists in an entity the user may see
	 */
	private function projectExists($projectId)
	{
		$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."projet WHERE rowid = ".((int) $projectId)." AND entity IN (".getEntity('project').")";
		$resql = $this->db->query($sql);

		return ($resql && $this->db->fetch_object($resql)) ? true : false;
	}

	/**
	 * Validate a product id; 0, '' and null mean "no product".
	 *
	 * @param  mixed $productId Product id
	 * @return int|null
	 *
	 * @throws EmapiextException 400
	 */
	private function checkProduct($productId)
	{
		if ($productId === null || $productId === '' || $productId === 0 || $productId === '0') {
			return null;
		}
		$productId = EmapiextValidator::id($productId, 'product_id');
		$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."product WHERE rowid = ".((int) $productId)." AND entity IN (".getEntity('product').")";
		$resql = $this->db->query($sql);
		if (!$resql || !$this->db->fetch_object($resql)) {
			throw new EmapiextException(400, 'product_id '.$productId.' does not exist');
		}
		return $productId;
	}

	/**
	 * Validate a user id.
	 *
	 * @param  mixed $userId User id
	 * @return int
	 *
	 * @throws EmapiextException 400
	 */
	private function checkUser($userId)
	{
		$userId = EmapiextValidator::id($userId, 'user_id');
		$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."user WHERE rowid = ".((int) $userId)." AND entity IN (".getEntity('user').")";
		$resql = $this->db->query($sql);
		if (!$resql || !$this->db->fetch_object($resql)) {
			throw new EmapiextException(400, 'user_id '.$userId.' does not exist');
		}
		return $userId;
	}

	/**
	 * Parse a date and build its timestamp in the server time zone.
	 *
	 * @param  mixed $date     Date string
	 * @param  mixed $withHour Forced hour mode or null
	 * @return array{timestamp:int,with_hour:int}
	 *
	 * @throws EmapiextException 400
	 */
	private function toTimestamp($date, $withHour)
	{
		$p = EmapiextValidator::parseDate($date, $withHour);
		$ts = dol_mktime($p['hour'], $p['minute'], $p['second'], $p['month'], $p['day'], $p['year'], 'tzserver');
		if ($ts === '' || $ts === false) {
			throw new EmapiextException(400, 'date is not a valid calendar date');
		}
		return array('timestamp' => (int) $ts, 'with_hour' => $p['with_hour']);
	}

	/**
	 * @param  object $obj Row from selectSql()
	 * @return array<string,mixed> Line in the documented shape
	 */
	private function rowToArray($obj)
	{
		return array(
			'id' => (int) $obj->rowid,
			'task_id' => (int) $obj->fk_element,
			'project_id' => (int) $obj->fk_projet,
			'thirdparty_id' => ($obj->fk_soc !== null && (int) $obj->fk_soc > 0) ? (int) $obj->fk_soc : null,
			'date' => substr((string) $obj->element_date, 0, 10),
			'datehour' => (string) $obj->element_datehour,
			'with_hour' => (int) $obj->element_date_withhour,
			'duration' => (int) $obj->element_duration,
			'user_id' => (int) $obj->fk_user,
			'product_id' => ($obj->fk_product !== null && (int) $obj->fk_product > 0) ? (int) $obj->fk_product : null,
			'note' => (string) $obj->note,
			'invoice_id' => ($obj->invoice_id !== null && (int) $obj->invoice_id > 0) ? (int) $obj->invoice_id : null,
			'invoice_line_id' => ($obj->invoice_line_id !== null && (int) $obj->invoice_line_id > 0) ? (int) $obj->invoice_line_id : null,
		);
	}

	/**
	 * @param  object $object Dolibarr object
	 * @return string Its error message
	 */
	private function objectError($object)
	{
		if (!empty($object->error)) {
			return (string) $object->error;
		}
		if (!empty($object->errors) && is_array($object->errors)) {
			return implode(', ', $object->errors);
		}
		if ($this->db->lasterror()) {
			dol_syslog('[EMAPIEXT] database error: '.$this->db->lasterror(), LOG_ERR);
			return 'database error, see the Dolibarr log';
		}
		return '';
	}

	/**
	 * Log a refusal (403 / 409) and raise it.
	 *
	 * @param  int    $code    HTTP code
	 * @param  string $key     Endpoint key
	 * @param  string $message Message
	 * @return void
	 *
	 * @throws EmapiextException
	 */
	private function refuse($code, $key, $message)
	{
		dol_syslog('[EMAPIEXT] '.$key.' refused ('.$code.') login='.$this->user->login.': '.$message, LOG_WARNING);
		throw new EmapiextException($code, $message);
	}
}
