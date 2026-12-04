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
 * \file    class/emapiextdocuments.class.php
 * \ingroup emapiext
 * \brief   Documents of an object: generate the PDF (build) and attach a file (attach).
 *
 * The client never sends a path. It names an element and an id; the table below gives the
 * class, the rights of the matching screen and the directory, which is always computed
 * from the loaded object the way the "Linked files" tab of that object does.
 */

if (!class_exists('EmapiextException')) {
	require_once __DIR__.'/emapiextexception.class.php';
}
if (!class_exists('EmapiextValidator')) {
	require_once __DIR__.'/emapiextvalidator.class.php';
}

/**
 * Documents service.
 */
class EmapiextDocuments
{
	/** Default of EMAPIEXT_BUILD_MAX_CONTENT_SIZE, in bytes */
	const DEFAULT_MAX_CONTENT_SIZE = 10485760;

	/** @var DoliDB */
	private $db;

	/** @var User */
	private $user;

	/** @var callable function (string $resource, int $id, string $dbtablename = '', string $feature2 = ''): bool */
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
	 * The elements handled. For each one:
	 *  - file, class: the core class;
	 *  - modules: names of the module, one of them must be enabled;
	 *  - read / write: rights, each entry is one alternative (OR), an entry being the
	 *    arguments of User::hasRight();
	 *  - access: arguments of the access check after the id (dbtablename, feature2), with
	 *    'resource' the first argument;
	 *  - conf: where the core keeps the output directory, most recent name first;
	 *  - subdir: fixed sub-directory under that root;
	 *  - dir: 'ref' (root/ref), 'exdir' (root/get_exdir()/ref) or 'id' (root/id);
	 *  - modulepart: value to use with the core GET /documents/download;
	 *  - attach, build: what is allowed;
	 *  - model_const: constant holding the default model; model_type: type in llx_document_model.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function elements()
	{
		return array(
			'invoice' => array(
				'file' => '/compta/facture/class/facture.class.php', 'class' => 'Facture', 'modules' => array('facture'),
				'write' => array(array('facture', 'creer')),
				'resource' => 'facture', 'access' => array(),
				'conf' => array(array('facture'), array('invoice')), 'subdir' => '', 'dir' => 'ref', 'modulepart' => 'facture',
				'attach' => true, 'build' => true, 'model_const' => 'FACTURE_ADDON_PDF', 'model_type' => 'invoice',
			),
			'supplier_invoice' => array(
				'file' => '/fourn/class/fournisseur.facture.class.php', 'class' => 'FactureFournisseur', 'modules' => array('fournisseur', 'supplier_invoice'),
				'write' => array(array('fournisseur', 'facture', 'creer'), array('supplier_invoice', 'creer')),
				'resource' => 'fournisseur', 'access' => array('facture_fourn', 'facture'),
				'conf' => array(array('supplier_invoice'), array('fournisseur', 'facture')), 'subdir' => '', 'dir' => 'exdir', 'modulepart' => 'facture_fournisseur',
				'attach' => true, 'build' => true, 'model_const' => 'INVOICE_SUPPLIER_ADDON_PDF', 'model_type' => 'invoice_supplier',
			),
			'order' => array(
				'file' => '/commande/class/commande.class.php', 'class' => 'Commande', 'modules' => array('commande'),
				'write' => array(array('commande', 'creer')),
				'resource' => 'commande', 'access' => array(),
				'conf' => array(array('commande'), array('order')), 'subdir' => '', 'dir' => 'ref', 'modulepart' => 'commande',
				'attach' => true, 'build' => true, 'model_const' => 'COMMANDE_ADDON_PDF', 'model_type' => 'order',
			),
			'supplier_order' => array(
				'file' => '/fourn/class/fournisseur.commande.class.php', 'class' => 'CommandeFournisseur', 'modules' => array('fournisseur', 'supplier_order'),
				'write' => array(array('fournisseur', 'commande', 'creer'), array('supplier_order', 'creer')),
				'resource' => 'fournisseur', 'access' => array('commande_fournisseur', 'commande'),
				'conf' => array(array('supplier_order'), array('fournisseur', 'commande')), 'subdir' => '', 'dir' => 'ref', 'modulepart' => 'commande_fournisseur',
				'attach' => true, 'build' => true, 'model_const' => 'COMMANDE_SUPPLIER_ADDON_PDF', 'model_type' => 'order_supplier',
			),
			'proposal' => array(
				'file' => '/comm/propal/class/propal.class.php', 'class' => 'Propal', 'modules' => array('propal'),
				'write' => array(array('propal', 'creer')),
				'resource' => 'propal', 'access' => array(),
				'conf' => array(array('propal')), 'subdir' => '', 'dir' => 'ref', 'modulepart' => 'propal',
				'attach' => true, 'build' => true, 'model_const' => 'PROPALE_ADDON_PDF', 'model_type' => 'propal',
			),
			'supplier_proposal' => array(
				'file' => '/supplier_proposal/class/supplier_proposal.class.php', 'class' => 'SupplierProposal', 'modules' => array('supplier_proposal'),
				'write' => array(array('supplier_proposal', 'creer')),
				'resource' => 'supplier_proposal', 'access' => array(),
				'conf' => array(array('supplier_proposal')), 'subdir' => '', 'dir' => 'ref', 'modulepart' => 'supplier_proposal',
				'attach' => true, 'build' => true, 'model_const' => 'SUPPLIER_PROPOSAL_ADDON_PDF', 'model_type' => 'supplier_proposal',
			),
			'contract' => array(
				'file' => '/contrat/class/contrat.class.php', 'class' => 'Contrat', 'modules' => array('contrat'),
				'write' => array(array('contrat', 'creer')),
				'resource' => 'contrat', 'access' => array(),
				'conf' => array(array('contrat'), array('contract')), 'subdir' => '', 'dir' => 'ref', 'modulepart' => 'contract',
				'attach' => true, 'build' => true, 'model_const' => 'CONTRACT_ADDON_PDF', 'model_type' => 'contract',
			),
			'intervention' => array(
				'file' => '/fichinter/class/fichinter.class.php', 'class' => 'Fichinter', 'modules' => array('ficheinter'),
				'write' => array(array('ficheinter', 'creer')),
				'resource' => 'fichinter', 'access' => array(),
				'conf' => array(array('ficheinter')), 'subdir' => '', 'dir' => 'ref', 'modulepart' => 'ficheinter',
				'attach' => true, 'build' => true, 'model_const' => 'FICHEINTER_ADDON_PDF', 'model_type' => 'ficheinter',
			),
			'shipment' => array(
				'file' => '/expedition/class/expedition.class.php', 'class' => 'Expedition', 'modules' => array('expedition'),
				'write' => array(array('expedition', 'creer')),
				'resource' => 'expedition', 'access' => array(),
				'conf' => array(array('expedition')), 'subdir' => '/sending', 'dir' => 'ref', 'modulepart' => 'expedition',
				'attach' => true, 'build' => true, 'model_const' => 'EXPEDITION_ADDON_PDF', 'model_type' => 'shipping',
			),
			'expensereport' => array(
				'file' => '/expensereport/class/expensereport.class.php', 'class' => 'ExpenseReport', 'modules' => array('expensereport'),
				'write' => array(array('expensereport', 'creer')),
				'resource' => 'expensereport', 'access' => array(),
				'conf' => array(array('expensereport')), 'subdir' => '', 'dir' => 'ref', 'modulepart' => 'expensereport',
				'attach' => true, 'build' => true, 'model_const' => 'EXPENSEREPORT_ADDON_PDF', 'model_type' => 'expensereport',
			),
			'project' => array(
				'file' => '/projet/class/project.class.php', 'class' => 'Project', 'modules' => array('projet'),
				'write' => array(array('projet', 'creer')),
				'resource' => 'project', 'access' => array(),
				'conf' => array(array('project'), array('projet')), 'subdir' => '', 'dir' => 'ref', 'modulepart' => 'project',
				'attach' => true, 'build' => true, 'model_const' => 'PROJECT_ADDON_PDF', 'model_type' => 'project',
			),
			'ticket' => array(
				'file' => '/ticket/class/ticket.class.php', 'class' => 'Ticket', 'modules' => array('ticket'),
				'write' => array(array('ticket', 'write')),
				'resource' => 'ticket', 'access' => array(),
				'conf' => array(array('ticket')), 'subdir' => '', 'dir' => 'ref', 'modulepart' => 'ticket',
				'attach' => true, 'build' => true, 'model_const' => 'TICKET_ADDON_PDF', 'model_type' => 'ticket',
			),
			'thirdparty' => array(
				'file' => '/societe/class/societe.class.php', 'class' => 'Societe', 'modules' => array('societe'),
				'write' => array(array('societe', 'creer')),
				'resource' => 'societe', 'access' => array(),
				'conf' => array(array('societe')), 'subdir' => '', 'dir' => 'id', 'modulepart' => 'societe',
				'attach' => true, 'build' => false, 'model_const' => '', 'model_type' => '',
			),
		);
	}

	/**
	 * Definition of an element, or 400.
	 *
	 * @param  mixed $element Element name sent by the client
	 * @return array<string,mixed>
	 *
	 * @throws EmapiextException 400
	 */
	public static function element($element)
	{
		$all = self::elements();
		if (!is_string($element) || $element === '' || !isset($all[$element])) {
			throw new EmapiextException(400, 'element is not supported; use one of: '.implode(', ', array_keys($all)));
		}
		return $all[$element];
	}

	/**
	 * Generate the document of an object.
	 *
	 * @param  array<string,mixed> $data element, id, model, langcode, return_content
	 * @return array<string,mixed>
	 *
	 * @throws EmapiextException 400, 403, 404, 413, 500
	 */
	public function build(array $data)
	{
		global $conf, $langs;

		$element = isset($data['element']) ? $data['element'] : null;
		$def = self::element($element);
		$id = EmapiextValidator::id(isset($data['id']) ? $data['id'] : null, 'id');
		$askedModel = EmapiextValidator::modelName(isset($data['model']) ? $data['model'] : null);
		$langcode = EmapiextValidator::langCode(isset($data['langcode']) ? $data['langcode'] : null);
		$returnContent = EmapiextValidator::flag(isset($data['return_content']) ? $data['return_content'] : 0, 'return_content');

		if (empty($def['build'])) {
			throw new EmapiextException(400, 'Document generation is not available for element '.$element);
		}
		$object = $this->loadObject($element, $def, $id, 'documents.build');

		if (!method_exists($object, 'generateDocument')) {
			throw new EmapiextException(400, 'No document model available for element '.$element.' on Dolibarr '.DOL_VERSION);
		}
		$model = $this->resolveModel($element, $def, $object, $askedModel);

		$outputlangs = $langs;
		if ($langcode !== '' && $langs->defaultlang != $langcode) {
			$outputlangs = new Translate('', $conf);
			$outputlangs->setDefaultLang($langcode);
		}
		// Same global options as the core Documents API.
		$hidedetails = getDolGlobalString('MAIN_GENERATE_DOCUMENTS_HIDE_DETAILS') ? 1 : 0;
		$hidedesc = getDolGlobalString('MAIN_GENERATE_DOCUMENTS_HIDE_DESC') ? 1 : 0;
		$hideref = getDolGlobalString('MAIN_GENERATE_DOCUMENTS_HIDE_REF') ? 1 : 0;

		require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';
		$dir = $this->objectDir($def, $object);
		$root = $this->outputRoot($def, $object);
		$before = $this->snapshot($dir);

		$result = $object->generateDocument($model, $outputlangs, $hidedetails, $hidedesc, $hideref);
		if ($result <= 0) {
			throw new EmapiextException(500, 'Error when generating the document: '.$this->objectError($object));
		}

		clearstatcache();
		$file = $this->findGenerated($dir, $before);
		if ($file === '') {
			throw new EmapiextException(500, 'The document was generated but no file was found in the directory of the object');
		}
		$size = (int) filesize($file);
		dol_syslog('[EMAPIEXT] documents.build login='.$this->user->login.' element='.$element.' id='.$id.' model='.$model.' size='.$size, LOG_INFO);

		$content = null;
		if ($returnContent) {
			$max = getDolGlobalInt('EMAPIEXT_BUILD_MAX_CONTENT_SIZE');
			if ($max <= 0) {
				$max = self::DEFAULT_MAX_CONTENT_SIZE;
			}
			if ($size > $max) {
				throw new EmapiextException(413, 'The document is generated on the server ('.$size.' bytes) but is larger than the '.$max.' bytes allowed in an answer; download it with GET /documents/download');
			}
			$content = base64_encode((string) file_get_contents($file));
		}

		return array(
			'element' => $element,
			'id' => $id,
			'modulepart' => $def['modulepart'],
			'filename' => basename($file),
			'relative_path' => $this->relativePath($root, $file),
			'size' => $size,
			'model' => $model,
			'content_base64' => $content,
		);
	}

	/**
	 * Attach a file to an object.
	 *
	 * @param  array<string,mixed> $data element, id, filename, content_base64, overwrite
	 * @return array<string,mixed>
	 *
	 * @throws EmapiextException 400, 403, 404, 409, 413, 500
	 */
	public function attach(array $data)
	{
		$element = isset($data['element']) ? $data['element'] : null;
		$def = self::element($element);
		$id = EmapiextValidator::id(isset($data['id']) ? $data['id'] : null, 'id');
		$rawName = EmapiextValidator::filename(isset($data['filename']) ? $data['filename'] : null);
		$overwrite = EmapiextValidator::flag(isset($data['overwrite']) ? $data['overwrite'] : 0, 'overwrite');
		if (!isset($data['content_base64']) || !is_string($data['content_base64']) || $data['content_base64'] === '') {
			throw new EmapiextException(400, 'content_base64 is required');
		}
		if (empty($def['attach'])) {
			throw new EmapiextException(400, 'Attaching a file is not available for element '.$element);
		}

		// The name the core would store, checked again: cleaning must never produce a refused name.
		$filename = EmapiextValidator::filename(dol_sanitizeFileName($rawName));

		$object = $this->loadObject($element, $def, $id, 'documents.attach');

		$maxKb = getDolGlobalInt('MAIN_UPLOAD_DOC');
		if ($maxKb <= 0) {
			$this->refuse(403, 'documents.attach', 'File uploads are disabled on this Dolibarr (MAIN_UPLOAD_DOC)');
		}
		// 4 base64 characters carry 3 bytes: refuse an oversized content before decoding it.
		if ((strlen($data['content_base64']) / 4) * 3 > ($maxKb * 1024) + 3) {
			throw new EmapiextException(413, 'The file is larger than the '.$maxKb.' KB allowed by this Dolibarr (MAIN_UPLOAD_DOC)');
		}
		$content = EmapiextValidator::base64($data['content_base64']);
		$size = strlen($content);
		if ($size > $maxKb * 1024) {
			throw new EmapiextException(413, 'The file is larger than the '.$maxKb.' KB allowed by this Dolibarr (MAIN_UPLOAD_DOC)');
		}

		require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';
		$root = $this->outputRoot($def, $object);
		$dir = $this->objectDir($def, $object);

		// Same rule as the core: a file with executable content is stored with a .noexe suffix.
		if (isAFileWithExecutableContent($filename) && !getDolGlobalString('MAIN_DOCUMENT_IS_OUTSIDE_WEBROOT_SO_NOEXE_NOT_REQUIRED')) {
			$filename .= '.noexe';
		}
		$dest = $dir.'/'.$filename;
		if (preg_match('/\.\./', $dest) || preg_match('/[<>|]/', $dest)) {
			throw new EmapiextException(400, 'filename must be a plain file name: no path, no ".."');
		}
		if (dol_is_file($dest) && !$overwrite) {
			$this->refuse(409, 'documents.attach', "A file named '".$filename."' already exists on this object; send overwrite=1 to replace it");
		}
		if (dol_mkdir($dir) < 0) {
			throw new EmapiextException(500, 'Error when creating the directory of the object');
		}

		$tmpdir = DOL_DATA_ROOT.'/admin/temp';
		if (dol_mkdir($tmpdir) < 0) {
			throw new EmapiextException(500, 'Error when creating the temporary directory');
		}
		$tmp = $tmpdir.'/emapiext_'.dol_print_date(dol_now(), 'dayhourlog').'_'.bin2hex(random_bytes(8)).'.tmp';
		if (file_put_contents($tmp, $content) !== $size) {
			@unlink($tmp);
			throw new EmapiextException(500, 'Error when writing the temporary file');
		}
		dolChmod($tmp);

		$viruses = dolCheckVirus($tmp, $dest);
		if (is_array($viruses) && count($viruses)) {
			@unlink($tmp);
			dol_syslog('[EMAPIEXT] documents.attach refused by antivirus login='.$this->user->login.' element='.$element.' id='.$id, LOG_WARNING);
			throw new EmapiextException(400, 'The file was refused by the antivirus');
		}

		$moreinfo = array(
			'note_private' => 'File uploaded using API /emapiext/documents/attach from IP '.getUserRemoteIP(),
			'src_object_type' => $object->table_element,
			'src_object_id' => $object->id,
			'gen_or_uploaded' => 'api',
		);
		// Moved and indexed in llx_ecm_files by the core, as its own Documents API does.
		$result = dol_move($tmp, $dest, '0', $overwrite, 1, 1, $moreinfo);
		if (!$result) {
			@unlink($tmp);
			throw new EmapiextException(500, 'Error when moving the file to the directory of the object');
		}
		clearstatcache();
		dol_syslog('[EMAPIEXT] documents.attach login='.$this->user->login.' element='.$element.' id='.$id.' size='.$size, LOG_INFO);

		return array(
			'element' => $element,
			'id' => $id,
			'modulepart' => $def['modulepart'],
			'filename' => $filename,
			'relative_path' => $this->relativePath($root, $dest),
			'size' => (int) filesize($dest),
		);
	}

	// ------------------------------------------------------------------ internals

	/**
	 * Module enabled, write right, object loaded, entity and access checked.
	 *
	 * @param  string              $element Element name
	 * @param  array<string,mixed> $def     Definition
	 * @param  int                 $id      Object id
	 * @param  string              $key     Endpoint key, for the log
	 * @return CommonObject
	 *
	 * @throws EmapiextException 400, 403, 404, 500
	 */
	private function loadObject($element, array $def, $id, $key)
	{
		$enabled = false;
		foreach ($def['modules'] as $module) {
			if (isModEnabled($module)) {
				$enabled = true;
				break;
			}
		}
		if (!$enabled) {
			throw new EmapiextException(400, 'The module of element '.$element.' is not enabled');
		}
		if (!$this->hasOneRight($def['write'])) {
			$this->refuse(403, $key, 'Missing permission to modify element '.$element.' ('.$this->rightsLabel($def['write']).')');
		}

		require_once DOL_DOCUMENT_ROOT.$def['file'];
		$class = $def['class'];
		$object = new $class($this->db);
		$result = $object->fetch($id);
		if ($result < 0 && empty($object->id)) {
			// Most classes answer 0 when the row is missing, a few answer a negative value.
			if ($this->db->lasterrno()) {
				throw new EmapiextException(500, 'Error when loading '.$element.' '.$id.': '.$this->objectError($object));
			}
			throw new EmapiextException(404, ucfirst($element).' '.$id.' not found');
		}
		if ($result == 0 || empty($object->id)) {
			throw new EmapiextException(404, ucfirst($element).' '.$id.' not found');
		}

		if (isset($object->entity) && (int) $object->entity > 0 && !empty($object->element)) {
			$entities = array_map('intval', explode(',', (string) getEntity($object->element)));
			if (!in_array((int) $object->entity, $entities, true)) {
				$this->refuse(403, $key, ucfirst($element).' '.$id.' belongs to another entity');
			}
		}
		$args = array_merge(array($def['resource'], (int) $object->id), $def['access']);
		if (!call_user_func_array($this->accessChecker, $args)) {
			$this->refuse(403, $key, 'Access to '.$element.' '.$id.' not allowed for login '.$this->user->login);
		}

		// Rules that go beyond the plain right.
		if ($element === 'project' && !empty($this->user->socid)) {
			// The core does not compare the third party of a project with the one of an external user.
			$projectSoc = !empty($object->socid) ? (int) $object->socid : (!empty($object->fk_soc) ? (int) $object->fk_soc : 0);
			if ($projectSoc !== (int) $this->user->socid) {
				$this->refuse(403, $key, 'Access to '.$element.' '.$id.' not allowed for login '.$this->user->login);
			}
		}
		if ($element === 'project' && $object->restrictedProjectArea($this->user, 'write') <= 0) {
			$this->refuse(403, $key, 'Project '.$id.' is not writable for login '.$this->user->login);
		}
		if ($element === 'expensereport') {
			$allowed = $this->user->getAllChildIds(1);
			$allowed[] = (int) $this->user->id;
			$all = getDolGlobalString('MAIN_USE_ADVANCED_PERMS') && $this->user->hasRight('expensereport', 'writeall_advance');
			if (!$all && !in_array((int) $object->fk_user_author, array_map('intval', $allowed), true)) {
				$this->refuse(403, $key, 'Expense report '.$id.' belongs to another user');
			}
		}

		return $object;
	}

	/**
	 * @param  array<int,string[]> $alternatives Rights, one is enough
	 * @return bool
	 */
	private function hasOneRight(array $alternatives)
	{
		foreach ($alternatives as $right) {
			if (count($right) === 3 ? $this->user->hasRight($right[0], $right[1], $right[2]) : $this->user->hasRight($right[0], $right[1])) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param  array<int,string[]> $alternatives Rights
	 * @return string "fournisseur/facture/creer or supplier_invoice/creer"
	 */
	private function rightsLabel(array $alternatives)
	{
		$out = array();
		foreach ($alternatives as $right) {
			$out[] = implode('/', $right);
		}
		return implode(' or ', $out);
	}

	/**
	 * Root directory of the documents of the element, for the entity of the object.
	 *
	 * @param  array<string,mixed> $def    Definition
	 * @param  CommonObject        $object Loaded object
	 * @return string
	 *
	 * @throws EmapiextException 500
	 */
	private function outputRoot(array $def, $object)
	{
		global $conf;

		$entity = !empty($object->entity) ? (int) $object->entity : (int) $conf->entity;
		foreach ($def['conf'] as $path) {
			$node = $conf;
			foreach ($path as $part) {
				if (!isset($node->$part) || !is_object($node->$part)) {
					$node = null;
					break;
				}
				$node = $node->$part;
			}
			if ($node === null) {
				continue;
			}
			if (isset($node->multidir_output) && is_array($node->multidir_output) && !empty($node->multidir_output[$entity])) {
				return rtrim($node->multidir_output[$entity], '/').$def['subdir'];
			}
			if (!empty($node->dir_output) && $entity === (int) $conf->entity) {
				return rtrim($node->dir_output, '/').$def['subdir'];
			}
		}
		throw new EmapiextException(500, 'The documents directory of this element is not defined for entity '.$entity);
	}

	/**
	 * Directory of the documents of the object, as its "Linked files" tab computes it.
	 *
	 * @param  array<string,mixed> $def    Definition
	 * @param  CommonObject        $object Loaded object
	 * @return string
	 *
	 * @throws EmapiextException 500
	 */
	private function objectDir(array $def, $object)
	{
		$root = $this->outputRoot($def, $object);
		if ($def['dir'] === 'id') {
			return $root.'/'.((int) $object->id);
		}
		$ref = dol_sanitizeFileName((string) $object->ref);
		if ($ref === '' || $ref === '.' || strpos($ref, '..') !== false) {
			throw new EmapiextException(500, 'The object has no usable reference for its documents directory');
		}
		if ($def['dir'] === 'exdir') {
			return $root.'/'.get_exdir($object->id, 2, 0, 0, $object, 'invoice_supplier').$ref;
		}
		return $root.'/'.$ref;
	}

	/**
	 * @param  string $root Root directory
	 * @param  string $file Full path under the root
	 * @return string Path relative to the root
	 */
	private function relativePath($root, $file)
	{
		$root = rtrim($root, '/').'/';
		if (strpos($file, $root) === 0) {
			return substr($file, strlen($root));
		}
		return basename($file);
	}

	/**
	 * @param  string $dir Directory
	 * @return array<string,string> File name => "mtime-size"
	 */
	private function snapshot($dir)
	{
		$out = array();
		if (is_dir($dir)) {
			foreach ((array) scandir($dir) as $name) {
				if ($name === '.' || $name === '..' || !is_file($dir.'/'.$name)) {
					continue;
				}
				$out[$name] = filemtime($dir.'/'.$name).'-'.filesize($dir.'/'.$name);
			}
		}
		return $out;
	}

	/**
	 * The file written by generateDocument(): the new or changed file of the directory
	 * (the most recent one when there are several, a PDF first).
	 *
	 * @param  string               $dir    Directory of the object
	 * @param  array<string,string> $before Result of snapshot() before the generation
	 * @return string Full path, '' when nothing was written
	 */
	private function findGenerated($dir, array $before)
	{
		$best = '';
		$bestScore = -1;
		foreach ($this->snapshot($dir) as $name => $sig) {
			if (isset($before[$name]) && $before[$name] === $sig) {
				continue;
			}
			if (preg_match('/(_preview.*\.png|\.meta|\.tmp)$/i', $name)) {
				continue;
			}
			$score = (int) filemtime($dir.'/'.$name) * 2 + (preg_match('/\.pdf$/i', $name) ? 1 : 0);
			if ($score > $bestScore) {
				$bestScore = $score;
				$best = $dir.'/'.$name;
			}
		}
		if ($best === '') {
			// Regenerated within the same second with the same size: the file is unchanged for
			// the snapshot. Fall back on the most recent PDF of the directory.
			foreach ($this->snapshot($dir) as $name => $sig) {
				if (!preg_match('/\.pdf$/i', $name)) {
					continue;
				}
				$score = (int) filemtime($dir.'/'.$name);
				if ($score > $bestScore && $score >= time() - 5) {
					$bestScore = $score;
					$best = $dir.'/'.$name;
				}
			}
		}
		return $best;
	}

	/**
	 * Model to use: the one asked, else the model of the object, else the default of the module.
	 *
	 * @param  string              $element Element name
	 * @param  array<string,mixed> $def     Definition
	 * @param  CommonObject        $object  Loaded object
	 * @param  string              $asked   Model sent by the client ('' when none)
	 * @return string
	 *
	 * @throws EmapiextException 400
	 */
	private function resolveModel($element, array $def, $object, $asked)
	{
		$objectModel = '';
		if (!empty($object->model_pdf)) {
			$objectModel = (string) $object->model_pdf;
		} elseif (!empty($object->modelpdf)) {
			$objectModel = (string) $object->modelpdf;
		}
		$default = $def['model_const'] !== '' ? getDolGlobalString($def['model_const']) : '';
		require_once DOL_DOCUMENT_ROOT.'/core/lib/functions2.lib.php';
		$enabled = getListOfModels($this->db, $def['model_type']);
		if (is_array($enabled) && !empty($enabled) && !array_key_exists($default, $enabled)) {
			// The default constant is empty or names a model that is not enabled (a constant left
			// behind by a migration, for instance): use the first enabled model instead.
			$names = array_keys($enabled);
			$default = (string) $names[0];
		}

		if ($asked !== '') {
			if ($asked !== $objectModel && $asked !== $default) {
				if (!is_array($enabled) || !array_key_exists($asked, $enabled)) {
					throw new EmapiextException(400, 'model '.$asked.' is not an enabled document model for element '.$element);
				}
			}
			return $asked;
		}
		if ($objectModel !== '') {
			return $objectModel;
		}
		if ($default !== '') {
			return $default;
		}
		throw new EmapiextException(400, 'No document model available for element '.$element.' on Dolibarr '.DOL_VERSION);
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
