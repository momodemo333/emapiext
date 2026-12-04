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
 * \file    class/emapiextvalidator.class.php
 * \ingroup emapiext
 * \brief   Pure validations of the request values. No Dolibarr function is used here,
 *          so every rule is unit tested without a Dolibarr installation.
 */

if (!class_exists('EmapiextException')) {
	require_once __DIR__.'/emapiextexception.class.php';
}

/**
 * Validations shared by the services.
 */
class EmapiextValidator
{
	/** Maximum number of ids in a batch */
	const MAX_BATCH_IDS = 500;

	/** Maximum (and default) page sizes of the time spent list */
	const MAX_LIST_LIMIT = 500;
	const DEFAULT_LIST_LIMIT = 100;

	/**
	 * Extensions always refused by documents/attach, whatever the core would accept.
	 * Compared without case, on the end of the file name.
	 *
	 * @return string[]
	 */
	public static function forbiddenExtensions()
	{
		return array('.php', '.phar', '.phtml', '.htaccess', '.user.ini');
	}

	/**
	 * A strictly positive integer id, or 400.
	 *
	 * @param  mixed  $value Value received
	 * @param  string $name  Parameter name for the message
	 * @return int
	 *
	 * @throws EmapiextException 400
	 */
	public static function id($value, $name = 'id')
	{
		if (is_int($value)) {
			$ok = true;
		} elseif (is_string($value)) {
			$ok = (bool) preg_match('/^[0-9]{1,18}$/', $value);
		} elseif (is_float($value)) {
			$ok = (floor($value) == $value && $value < 1.0e15);
		} else {
			$ok = false;
		}
		if (!$ok || (int) $value <= 0) {
			throw new EmapiextException(400, $name.' must be a positive integer');
		}
		return (int) $value;
	}

	/**
	 * An optional id: null, '' and absent mean "not sent"; anything else must be a valid id.
	 *
	 * @param  mixed  $value Value received
	 * @param  string $name  Parameter name
	 * @return int|null
	 *
	 * @throws EmapiextException 400
	 */
	public static function optionalId($value, $name)
	{
		if ($value === null || $value === '') {
			return null;
		}
		return self::id($value, $name);
	}

	/**
	 * The "ids" list of a batch: 1 to 500 positive integers, duplicates removed, order kept.
	 *
	 * @param  mixed $value Value received
	 * @return int[]
	 *
	 * @throws EmapiextException 400
	 */
	public static function idList($value)
	{
		if (!is_array($value) || count($value) === 0) {
			throw new EmapiextException(400, 'ids must be a non-empty array of time spent ids');
		}
		$ids = array();
		foreach ($value as $one) {
			$id = self::id($one, 'ids[]');
			$ids[$id] = $id;
		}
		if (count($ids) > self::MAX_BATCH_IDS) {
			throw new EmapiextException(400, 'ids accepts at most '.self::MAX_BATCH_IDS.' entries');
		}
		return array_values($ids);
	}

	/**
	 * A flag sent as 0/1, true/false, "0"/"1", "true"/"false".
	 *
	 * @param  mixed  $value Value received
	 * @param  string $name  Parameter name
	 * @return int 0 or 1
	 *
	 * @throws EmapiextException 400
	 */
	public static function flag($value, $name)
	{
		if ($value === null || $value === '' || $value === false || $value === 0 || $value === '0' || $value === 'false') {
			return 0;
		}
		if ($value === true || $value === 1 || $value === '1' || $value === 'true') {
			return 1;
		}
		throw new EmapiextException(400, $name.' must be 0 or 1');
	}

	/**
	 * Parse "YYYY-MM-DD" or "YYYY-MM-DD HH:MM[:SS]" into its parts. The caller builds the
	 * timestamp in the server time zone.
	 *
	 * @param  mixed $date     Date string
	 * @param  mixed $withHour Forced hour mode, or null / '' to infer it from the string
	 * @return array{year:int,month:int,day:int,hour:int,minute:int,second:int,with_hour:int}
	 *
	 * @throws EmapiextException 400
	 */
	public static function parseDate($date, $withHour = null)
	{
		$m = array();
		if (!is_string($date) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2}))?)?$/', trim($date), $m)) {
			throw new EmapiextException(400, 'date must be YYYY-MM-DD (date only) or YYYY-MM-DD HH:MM[:SS] (with hour)');
		}
		$hasTime = isset($m[4]) && $m[4] !== '';
		if ($withHour === null || $withHour === '') {
			$withHour = $hasTime ? 1 : 0;
		} else {
			$withHour = self::flag($withHour, 'with_hour');
		}
		if ($withHour && !$hasTime) {
			throw new EmapiextException(400, 'with_hour is true but the date has no time; send YYYY-MM-DD HH:MM:SS');
		}
		if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
			throw new EmapiextException(400, 'date is not a valid calendar date');
		}
		$hour = $hasTime ? (int) $m[4] : 0;
		$minute = $hasTime ? (int) $m[5] : 0;
		$second = ($hasTime && isset($m[6]) && $m[6] !== '') ? (int) $m[6] : 0;
		if ($hour > 23 || $minute > 59 || $second > 59) {
			throw new EmapiextException(400, 'date has an invalid time');
		}
		if (!$withHour) {
			// A line without hour is stored at 12:00, like the Dolibarr timesheet does.
			$hour = 12;
			$minute = 0;
			$second = 0;
		}

		return array(
			'year' => (int) $m[1], 'month' => (int) $m[2], 'day' => (int) $m[3],
			'hour' => $hour, 'minute' => $minute, 'second' => $second,
			'with_hour' => $withHour ? 1 : 0,
		);
	}

	/**
	 * A day bound of a list filter: "YYYY-MM-DD" only.
	 *
	 * @param  mixed  $value Value received
	 * @param  string $name  Parameter name
	 * @return string|null Normalised day, or null when not sent
	 *
	 * @throws EmapiextException 400
	 */
	public static function dayFilter($value, $name)
	{
		if ($value === null || $value === '') {
			return null;
		}
		$m = array();
		if (!is_string($value) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
			throw new EmapiextException(400, $name.' must be a valid date YYYY-MM-DD');
		}
		return $value;
	}

	/**
	 * limit and page of a list.
	 *
	 * @param  mixed $limit Limit received (null or '' = default)
	 * @param  mixed $page  Page received (null or '' = 0)
	 * @return array{limit:int,page:int}
	 *
	 * @throws EmapiextException 400
	 */
	public static function paging($limit, $page)
	{
		if ($limit === null || $limit === '') {
			$limit = self::DEFAULT_LIST_LIMIT;
		} elseif (!preg_match('/^[0-9]{1,6}$/', (string) $limit) || (int) $limit < 1 || (int) $limit > self::MAX_LIST_LIMIT) {
			throw new EmapiextException(400, 'limit must be between 1 and '.self::MAX_LIST_LIMIT);
		}
		if ($page === null || $page === '') {
			$page = 0;
		} elseif (!preg_match('/^[0-9]{1,9}$/', (string) $page)) {
			throw new EmapiextException(400, 'page must be a positive integer or 0');
		}
		return array('limit' => (int) $limit, 'page' => (int) $page);
	}

	/**
	 * A duration in seconds, strictly positive.
	 *
	 * @param  mixed $value Value received
	 * @return int
	 *
	 * @throws EmapiextException 400
	 */
	public static function duration($value)
	{
		if ((!is_int($value) && !(is_string($value) && preg_match('/^[0-9]{1,9}$/', $value))) || (int) $value <= 0) {
			throw new EmapiextException(400, 'duration must be a positive number of seconds');
		}
		return (int) $value;
	}

	/**
	 * A progress percentage, 0 to 100.
	 *
	 * @param  mixed $value Value received
	 * @return int
	 *
	 * @throws EmapiextException 400
	 */
	public static function progress($value)
	{
		if ((!is_int($value) && !(is_string($value) && preg_match('/^[0-9]{1,3}$/', $value))) || (int) $value < 0 || (int) $value > 100) {
			throw new EmapiextException(400, 'progress must be between 0 and 100');
		}
		return (int) $value;
	}

	/**
	 * Check a file name sent by the client. Called on the raw name and again on the name
	 * cleaned by the core, so that no cleaning can turn an accepted name into a refused one.
	 *
	 * @param  mixed $filename File name
	 * @return string The trimmed name
	 *
	 * @throws EmapiextException 400
	 */
	public static function filename($filename)
	{
		if (!is_string($filename)) {
			throw new EmapiextException(400, 'filename is required');
		}
		$name = trim($filename);
		if ($name === '' || $name === '.') {
			throw new EmapiextException(400, 'filename is required');
		}
		if (strpos($name, '..') !== false || strpos($name, '/') !== false || strpos($name, '\\') !== false || strpos($name, "\0") !== false) {
			throw new EmapiextException(400, 'filename must be a plain file name: no path, no ".."');
		}
		if (preg_match('/[<>|:*?"]/', $name) || $name[0] === '.') {
			throw new EmapiextException(400, 'filename contains a forbidden character or starts with a dot');
		}
		$lower = strtolower(rtrim($name, " ."));
		foreach (self::forbiddenExtensions() as $ext) {
			if (substr($lower, -strlen($ext)) === $ext) {
				throw new EmapiextException(400, 'files ending with '.$ext.' are refused');
			}
		}
		// A refused extension hidden before another one (x.php.txt is harmless, x.php.noexe too),
		// but "x.php." or "x.php " would be stored as x.php on some file systems: covered by rtrim above.
		return $name;
	}

	/**
	 * Decode a strict base64 content.
	 *
	 * @param  mixed $content Base64 string
	 * @return string Binary content
	 *
	 * @throws EmapiextException 400
	 */
	public static function base64($content)
	{
		if (!is_string($content) || $content === '') {
			throw new EmapiextException(400, 'content_base64 is required');
		}
		$clean = str_replace(array("\r", "\n"), '', $content);
		$decoded = base64_decode($clean, true);
		if ($decoded === false || $decoded === '' || strlen($clean) % 4 !== 0) {
			throw new EmapiextException(400, 'content_base64 is not valid base64');
		}
		return $decoded;
	}

	/**
	 * A language code such as fr_FR.
	 *
	 * @param  mixed $value Value received
	 * @return string '' when not sent
	 *
	 * @throws EmapiextException 400
	 */
	public static function langCode($value)
	{
		if ($value === null || $value === '') {
			return '';
		}
		if (!is_string($value) || !preg_match('/^[a-z]{2}_[A-Z]{2}$/', $value)) {
			throw new EmapiextException(400, 'langcode must look like fr_FR');
		}
		return $value;
	}

	/**
	 * A document model name (letters, digits, _ - . : and spaces for ODT paths are refused).
	 *
	 * @param  mixed $value Value received
	 * @return string '' when not sent
	 *
	 * @throws EmapiextException 400
	 */
	public static function modelName($value)
	{
		if ($value === null || $value === '') {
			return '';
		}
		if (!is_string($value) || !preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $value)) {
			throw new EmapiextException(400, 'model must be the name of a document model (letters, digits, _ and -)');
		}
		return $value;
	}
}
