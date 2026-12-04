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
 * \file    class/emapiextexception.class.php
 * \ingroup emapiext
 * \brief   Error raised by the services; the code is the HTTP status the API answers.
 */

/**
 * Service error carrying an HTTP status code (400, 403, 404, 409, 413, 500, 501).
 */
class EmapiextException extends Exception
{
	/**
	 * @param int    $httpCode HTTP status code
	 * @param string $message  Message for the API client
	 */
	public function __construct($httpCode, $message)
	{
		parent::__construct((string) $message, (int) $httpCode);
	}

	/**
	 * @return int HTTP status code
	 */
	public function getHttpCode()
	{
		return (int) $this->getCode();
	}
}
