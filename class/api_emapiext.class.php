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
 * \file    class/api_emapiext.class.php
 * \ingroup emapiext
 * \brief   REST endpoints missing from, or broken in, the Dolibarr core API.
 *
 * Thin class: each method checks that the endpoint is exposed on this Dolibarr (else 501),
 * checks the plain rights, then delegates to a service. The services know nothing about
 * Restler and raise EmapiextException, converted here into RestException.
 * Ids are declared as strings on purpose: the module validates them itself so that
 * 0, -1 and "abc" all answer 400.
 */

use Luracast\Restler\RestException;

dol_include_once('/emapiext/lib/emapiext.lib.php');
dol_include_once('/emapiext/class/emapiextexception.class.php');
dol_include_once('/emapiext/class/emapiextvalidator.class.php');

/**
 * emAPI Extended
 *
 * @access protected
 * @class  DolibarrApiAccess {@requires user,external}
 */
class Emapiext extends DolibarrApi
{
	/** @var EmapiextRegistry|null */
	private $registry = null;

	/**
	 * Constructor
	 */
	public function __construct()
	{
		global $db;
		$this->db = $db;
	}

	/**
	 * State of the module: versions and, for each endpoint, whether it is exposed on this Dolibarr and why.
	 *
	 * @return array Module version, Dolibarr version, PHP version (administrators only) and the list of endpoints
	 *
	 * @url GET status
	 */
	public function getStatus()
	{
		self::assertModuleEnabled();
		$registry = $this->registry();

		$status = array(
			'module' => 'emapiext',
			'version' => EmapiextRegistry::MODULE_VERSION,
			'dolibarr_version' => $registry->getVersion(),
		);
		// The exact PHP version is for administrators only, as the core does for its setup data.
		if (!empty(DolibarrApiAccess::$user->admin)) {
			$status['php_version'] = PHP_VERSION;
		}
		$status['endpoints'] = $registry->all();

		return $status;
	}

	/**
	 * List time spent lines.
	 *
	 * Without the right to read all projects, only the lines of the projects you may see are returned.
	 *
	 * @param string $project_id Project id {@from query}
	 * @param string $task_id    Task id {@from query}
	 * @param string $user_id    User id {@from query}
	 * @param string $invoiced   0 = not invoiced, 1 = invoiced {@from query}
	 * @param string $date_start First day, YYYY-MM-DD, included {@from query}
	 * @param string $date_end   Last day, YYYY-MM-DD, included {@from query}
	 * @param string $limit      Page size, 100 by default, 500 at most {@from query}
	 * @param string $page       Page number, from 0 {@from query}
	 * @return array Lines, most recent first
	 *
	 * @url GET timespent
	 *
	 * @throws RestException 400, 403, 501
	 */
	public function getTimeSpentList($project_id = '', $task_id = '', $user_id = '', $invoiced = '', $date_start = '', $date_end = '', $limit = '', $page = '')
	{
		$filters = array(
			'project_id' => $project_id, 'task_id' => $task_id, 'user_id' => $user_id, 'invoiced' => $invoiced,
			'date_start' => $date_start, 'date_end' => $date_end, 'limit' => $limit, 'page' => $page,
		);

		return $this->run('timespent.list', array(array('projet', 'lire')), function () use ($filters) {
			return $this->timespent()->listLines($filters);
		}, 'projet');
	}

	/**
	 * Get one time spent line.
	 *
	 * @param string $id Time spent id
	 * @return array Line
	 *
	 * @url GET timespent/{id}
	 *
	 * @throws RestException 400, 403, 404, 501
	 */
	public function getTimeSpent($id)
	{
		return $this->run('timespent.get', array(array('projet', 'lire')), function () use ($id) {
			return $this->timespent()->getLine($id);
		}, 'projet');
	}

	/**
	 * Create a time spent line on a task, with or without a start hour, with a product.
	 *
	 * Body: { "task_id": 12, "date": "2026-11-04" or "2026-11-04 09:30:00", "duration": 2700,
	 *         "with_hour": 0, "user_id": 0, "note": "...", "product_id": 1, "progress": 50 }
	 * A date without a time creates a date-only line. Times are local time of the Dolibarr server.
	 *
	 * @param array $request_data Request data
	 * @return array Created line
	 *
	 * @url POST timespent
	 *
	 * @throws RestException 400, 403, 404, 500, 501
	 */
	public function postTimeSpent($request_data = null)
	{
		$data = self::body($request_data);

		return $this->run('timespent.create', array(array('projet', 'creer')), function () use ($data) {
			return $this->timespent()->create($data);
		}, 'projet');
	}

	/**
	 * Update a time spent line. Only the fields sent are changed; the invoice link is never touched.
	 *
	 * Body (all optional): { "date": "...", "with_hour": 0, "duration": 1800, "note": "...", "product_id": 1, "user_id": 3 }
	 * "product_id": 0 removes the product. A line already invoiced is refused (409).
	 *
	 * @param string $id           Time spent id
	 * @param array  $request_data Request data
	 * @return array Updated line
	 *
	 * @url PUT timespent/{id}
	 *
	 * @throws RestException 400, 403, 404, 409, 500, 501
	 */
	public function putTimeSpent($id, $request_data = null)
	{
		$data = self::body($request_data);

		return $this->run('timespent.update', array(array('projet', 'creer')), function () use ($id, $data) {
			return $this->timespent()->update($id, $data);
		}, 'projet');
	}

	/**
	 * Link a time spent line to an invoice.
	 *
	 * Body: { "invoice_id": 45, "invoice_line_id": 120, "force": 0 } (invoice_line_id and force are optional: leave invoice_line_id out when there is none)
	 * Linking again to the same invoice answers 200. "force": 1 accepts an invoice of another third party than the project's.
	 *
	 * @param string $id           Time spent id
	 * @param array  $request_data Request data
	 * @return array Line
	 *
	 * @url POST timespent/{id}/setinvoiced
	 *
	 * @throws RestException 400, 403, 404, 409, 500, 501
	 */
	public function postTimeSpentSetInvoiced($id, $request_data = null)
	{
		$data = self::body($request_data);

		return $this->run('timespent.setinvoiced', array(array('projet', 'creer'), array('facture', 'lire'), array('facture', 'creer')), function () use ($id, $data) {
			return $this->timespent()->setInvoiced($id, $data);
		}, 'projet');
	}

	/**
	 * Unlink a time spent line from its invoice. A line that is not linked answers 200.
	 *
	 * @param string $id Time spent id
	 * @return array Line
	 *
	 * @url POST timespent/{id}/setnotinvoiced
	 *
	 * @throws RestException 400, 403, 404, 500, 501
	 */
	public function postTimeSpentSetNotInvoiced($id)
	{
		return $this->run('timespent.setnotinvoiced', array(array('projet', 'creer')), function () use ($id) {
			return $this->timespent()->setNotInvoiced($id);
		}, 'projet');
	}

	/**
	 * Link several time spent lines to an invoice, all or nothing.
	 *
	 * Body: { "ids": [1, 2, 3], "invoice_id": 45, "force": 0 } (500 ids at most)
	 *
	 * @param array $request_data Request data
	 * @return array {"count": n, "lines": [...]}
	 *
	 * @url POST timespent/setinvoiced
	 *
	 * @throws RestException 400, 403, 404, 409, 500, 501
	 */
	public function postTimeSpentSetInvoicedBatch($request_data = null)
	{
		$data = self::body($request_data);

		return $this->run('timespent.setinvoiced.batch', array(array('projet', 'creer'), array('facture', 'lire'), array('facture', 'creer')), function () use ($data) {
			return $this->timespent()->setInvoicedBatch($data);
		}, 'projet');
	}

	/**
	 * Unlink several time spent lines from their invoice, all or nothing.
	 *
	 * Body: { "ids": [1, 2, 3] } (500 ids at most)
	 *
	 * @param array $request_data Request data
	 * @return array {"count": n, "lines": [...]}
	 *
	 * @url POST timespent/setnotinvoiced
	 *
	 * @throws RestException 400, 403, 404, 500, 501
	 */
	public function postTimeSpentSetNotInvoicedBatch($request_data = null)
	{
		$data = self::body($request_data);

		return $this->run('timespent.setnotinvoiced.batch', array(array('projet', 'creer')), function () use ($data) {
			return $this->timespent()->setNotInvoicedBatch($data);
		}, 'projet');
	}

	/**
	 * Generate the document (PDF) of an object from its element name and id.
	 *
	 * Body: { "element": "invoice", "id": 45, "model": "", "langcode": "fr_FR", "return_content": 0 }
	 * Elements: invoice, supplier_invoice, order, supplier_order, proposal, supplier_proposal, contract,
	 * intervention, shipment, expensereport, project, ticket (Dolibarr 20+).
	 *
	 * @param array $request_data Request data
	 * @return array File generated (name, relative path, size, model, content in base64 when asked)
	 *
	 * @url POST documents/build
	 *
	 * @throws RestException 400, 403, 404, 413, 500, 501
	 */
	public function postDocumentsBuild($request_data = null)
	{
		$data = self::body($request_data);

		return $this->run('documents.build', array(), function () use ($data) {
			return $this->documents()->build($data);
		});
	}

	/**
	 * Attach a file to an object from its element name and id. No path is accepted.
	 *
	 * Body: { "element": "supplier_invoice", "id": 12, "filename": "scan.pdf", "content_base64": "...", "overwrite": 0 }
	 * Elements: those of documents/build, plus thirdparty.
	 *
	 * @param array $request_data Request data
	 * @return array File stored (name, relative path, size)
	 *
	 * @url POST documents/attach
	 *
	 * @throws RestException 400, 403, 404, 409, 413, 500, 501
	 */
	public function postDocumentsAttach($request_data = null)
	{
		$data = self::body($request_data);

		return $this->run('documents.attach', array(), function () use ($data) {
			return $this->documents()->attach($data);
		});
	}

	/**
	 * List the leave types.
	 *
	 * @param string $active 1 = active types (default), 0 = inactive, -1 = all {@from query}
	 * @return array Leave types
	 *
	 * @url GET holidays/types
	 *
	 * @throws RestException 400, 403, 501
	 */
	public function getHolidaysTypes($active = '1')
	{
		return $this->run('holidays.types', array(array('holiday', 'read')), function () use ($active) {
			return $this->holidays()->types($active);
		}, 'holiday');
	}

	/**
	 * Leave balances: yours, your subordinates', everybody's with the right to read all leave requests.
	 *
	 * @param string $user_id User id, empty for every user you may see {@from query}
	 * @param string $type_id Leave type id, empty for every type that holds a balance {@from query}
	 * @return array Balances
	 *
	 * @url GET holidays/balances
	 *
	 * @throws RestException 400, 403, 501
	 */
	public function getHolidaysBalances($user_id = '', $type_id = '')
	{
		return $this->run('holidays.balances', array(array('holiday', 'read')), function () use ($user_id, $type_id) {
			return $this->holidays()->balances($user_id, $type_id);
		}, 'holiday');
	}

	/**
	 * Set the HTML signature of a user (Dolibarr 20+, where the core PUT /users/{id} strips the HTML).
	 *
	 * Body: { "signature": "<p>...</p>" } (an empty string clears it)
	 *
	 * @param string $id           User id
	 * @param array  $request_data Request data
	 * @return array {"id": 3, "signature": "..."} as stored
	 *
	 * @url PUT users/{id}/signature
	 *
	 * @throws RestException 400, 403, 404, 500, 501
	 */
	public function putUserSignature($id, $request_data = null)
	{
		$data = self::body($request_data);

		return $this->run('users.signature', array(), function () use ($id, $data) {
			return $this->misc()->setUserSignature($id, $data);
		});
	}

	/**
	 * Delete a ticket (Dolibarr 20 to 24, where the core DELETE /tickets/{id} fails).
	 *
	 * @param string $id Ticket id
	 * @return array Success
	 *
	 * @url DELETE tickets/{id}
	 *
	 * @throws RestException 400, 403, 404, 500, 501
	 */
	public function deleteTicket($id)
	{
		return $this->run('tickets.delete', array(), function () use ($id) {
			$this->misc()->deleteTicket($id);
			return array('success' => array('code' => 200, 'message' => 'Ticket deleted'));
		});
	}

	// ------------------------------------------------------------------ plumbing

	/**
	 * Run an endpoint: exposed on this version (else 501), module of the feature enabled
	 * (else 400), plain rights (else 403), then the service; service errors become RestException.
	 *
	 * @param  string              $key      Endpoint key of the registry
	 * @param  array<int,string[]> $rights   Rights all required, each one as arguments of User::hasRight()
	 * @param  callable            $callback function (): mixed
	 * @param  string              $module   Module that must be enabled, '' for none
	 * @return mixed
	 *
	 * @throws RestException
	 */
	private function run($key, array $rights, $callback, $module = '')
	{
		self::assertModuleEnabled();
		try {
			$this->registry()->assertActive($key);
			if ($module !== '' && !isModEnabled($module)) {
				throw new EmapiextException(400, 'Module '.$module.' is not enabled');
			}
			foreach ($rights as $right) {
				$ok = count($right) === 3 ? DolibarrApiAccess::$user->hasRight($right[0], $right[1], $right[2]) : DolibarrApiAccess::$user->hasRight($right[0], $right[1]);
				if (!$ok) {
					dol_syslog('[EMAPIEXT] '.$key.' refused (403) login='.DolibarrApiAccess::$user->login.': missing permission '.implode('/', $right), LOG_WARNING);
					throw new EmapiextException(403, 'Missing permission '.implode('/', $right));
				}
			}
			return call_user_func($callback);
		} catch (EmapiextException $e) {
			throw new RestException($e->getHttpCode(), $e->getMessage());
		}
	}

	/**
	 * The core loads this class from its file whatever the state of the module:
	 * a disabled emapiext must not answer.
	 *
	 * @return void
	 *
	 * @throws RestException 501 when the module is disabled
	 */
	private static function assertModuleEnabled()
	{
		if (!isModEnabled('emapiext')) {
			throw new RestException(501, 'Module emapiext is disabled');
		}
	}

	/**
	 * @param  mixed $request_data Body decoded by Restler
	 * @return array<string,mixed>
	 */
	private static function body($request_data)
	{
		return is_array($request_data) ? $request_data : array();
	}

	/**
	 * @return EmapiextRegistry
	 */
	private function registry()
	{
		if ($this->registry === null) {
			$this->registry = emapiext_registry();
		}
		return $this->registry;
	}

	/**
	 * The access check of the core API, as a callable for the services.
	 * At most 6 parameters exist before Dolibarr 25: only the first four are used.
	 *
	 * @return callable
	 */
	private function accessChecker()
	{
		return function ($resource, $id, $dbtablename = '', $feature2 = '') {
			return (bool) DolibarrApi::_checkAccessToResource($resource, (int) $id, $dbtablename, $feature2);
		};
	}

	/**
	 * @return EmapiextTimespent
	 */
	private function timespent()
	{
		dol_include_once('/emapiext/class/emapiexttimespent.class.php');

		return new EmapiextTimespent($this->db, DolibarrApiAccess::$user, $this->accessChecker());
	}

	/**
	 * @return EmapiextDocuments
	 */
	private function documents()
	{
		dol_include_once('/emapiext/class/emapiextdocuments.class.php');

		return new EmapiextDocuments($this->db, DolibarrApiAccess::$user, $this->accessChecker());
	}

	/**
	 * @return EmapiextHolidays
	 */
	private function holidays()
	{
		dol_include_once('/emapiext/class/emapiextholidays.class.php');

		return new EmapiextHolidays($this->db, DolibarrApiAccess::$user);
	}

	/**
	 * @return EmapiextMisc
	 */
	private function misc()
	{
		dol_include_once('/emapiext/class/emapiextmisc.class.php');

		return new EmapiextMisc($this->db, DolibarrApiAccess::$user, $this->accessChecker());
	}
}
