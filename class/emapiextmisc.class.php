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
 * \file    class/emapiextmisc.class.php
 * \ingroup emapiext
 * \brief   Fixes of core endpoints: HTML signature of a user, deletion of a ticket.
 */

dol_include_once('/emapiext/class/emapiextexception.class.php');
dol_include_once('/emapiext/class/emapiextvalidator.class.php');

/**
 * Small fixes service.
 */
class EmapiextMisc
{
	/** @var DoliDB */
	private $db;

	/** @var User */
	private $user;

	/** @var callable function (string $resource, int $id, string $dbtablename = ''): bool */
	private $accessChecker;

	/**
	 * @param DoliDB   $db            Database handler
	 * @param User     $user          User of the API call
	 * @param callable $accessChecker Access check of the API
	 */
	public function __construct($db, $user, $accessChecker)
	{
		$this->db = $db;
		$this->user = $user;
		$this->accessChecker = $accessChecker;
	}

	/**
	 * Set the HTML signature of a user, cleaned by the filter the user card applies
	 * to this field (restricthtml).
	 *
	 * @param  mixed               $id   User id
	 * @param  array<string,mixed> $data signature
	 * @return array{id:int,signature:string}
	 *
	 * @throws EmapiextException 400, 403, 404, 500
	 */
	public function setUserSignature($id, array $data)
	{
		$id = EmapiextValidator::id($id, 'id');
		if (!array_key_exists('signature', $data) || !is_string($data['signature'])) {
			throw new EmapiextException(400, 'signature is required (a string; an empty string clears it)');
		}

		$self = ((int) $this->user->id === $id);
		$allowed = !empty($this->user->admin) || $this->user->hasRight('user', 'user', 'creer') || ($self && $this->user->hasRight('user', 'self', 'creer'));
		if (!$allowed) {
			$this->refuse(403, 'users.signature', 'Missing permission to modify this user (user/user/creer, or user/self/creer for oneself)');
		}

		require_once DOL_DOCUMENT_ROOT.'/user/class/user.class.php';
		$target = new User($this->db);
		if ($target->fetch($id) <= 0 || empty($target->id)) {
			throw new EmapiextException(404, 'User not found');
		}
		if (!call_user_func($this->accessChecker, 'user', (int) $target->id, 'user')) {
			$this->refuse(403, 'users.signature', 'Access not allowed for login '.$this->user->login);
		}
		if (!empty($target->admin) && empty($this->user->admin)) {
			$this->refuse(403, 'users.signature', 'Only an administrator can modify an administrator');
		}

		$target->signature = self::cleanSignature($data['signature']);
		if ($target->update($this->user) < 0) {
			throw new EmapiextException(500, 'Error when updating the user: '.(!empty($target->error) ? $target->error : implode(', ', (array) $target->errors)));
		}
		// The content of the signature is never logged.
		dol_syslog('[EMAPIEXT] users.signature login='.$this->user->login.' id='.$id, LOG_INFO);

		$check = new User($this->db);
		$check->fetch($id);

		return array('id' => $id, 'signature' => (string) $check->signature);
	}

	/**
	 * Same cleaning as GETPOST('signature', 'restricthtml') on the user card.
	 *
	 * @param  string $html Signature received
	 * @return string
	 */
	public static function cleanSignature($html)
	{
		if (function_exists('sanitizeVal')) {
			return (string) sanitizeVal($html, 'restricthtml');
		}
		return (string) dol_htmlwithnojs(dol_string_onlythesehtmltags($html, 0, 1, 1));
	}

	/**
	 * Delete a ticket. files.lib.php is loaded first: Ticket::delete() of Dolibarr 20 to 24
	 * calls dol_is_dir() without including it.
	 *
	 * @param  mixed $id Ticket id
	 * @return void
	 *
	 * @throws EmapiextException 400, 403, 404, 500
	 */
	public function deleteTicket($id)
	{
		$id = EmapiextValidator::id($id, 'id');
		if (!isModEnabled('ticket')) {
			throw new EmapiextException(400, 'The module of element ticket is not enabled');
		}
		if (!$this->user->hasRight('ticket', 'delete')) {
			$this->refuse(403, 'tickets.delete', 'Missing permission to delete tickets (ticket/delete)');
		}

		require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';
		require_once DOL_DOCUMENT_ROOT.'/ticket/class/ticket.class.php';
		$ticket = new Ticket($this->db);
		if ($ticket->fetch($id) <= 0 || empty($ticket->id)) {
			throw new EmapiextException(404, 'Ticket not found');
		}
		if (!call_user_func($this->accessChecker, 'ticket', (int) $ticket->id)) {
			$this->refuse(403, 'tickets.delete', 'Access not allowed for login '.$this->user->login);
		}

		if ($ticket->delete($this->user) <= 0) {
			throw new EmapiextException(500, 'Error when deleting ticket: '.(!empty($ticket->error) ? $ticket->error : implode(', ', (array) $ticket->errors)));
		}
		dol_syslog('[EMAPIEXT] tickets.delete login='.$this->user->login.' id='.$id, LOG_INFO);
	}

	/**
	 * Log a refusal and raise it.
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
