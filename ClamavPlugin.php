<?php

/**
 * @file plugins/generic/clamav/ClamavPlugin.inc.php
 *
 * Copyright (c) 2018 University of Pittsburgh
 * Distributed under the GNU GPL v2 or later. For full terms see the LICENSE file.
 *
 * @class ClamavPlugin
 * @ingroup plugins_generic_clamav
 *
 * @brief ClamAV plugin class
 */

namespace APP\plugins\generic\clamav;

use PKP\plugins\GenericPlugin;
use PKP\config\Config;
use PKP\plugins\Hook;
use PKP\linkAction\LinkAction;
use PKP\linkAction\request\AjaxModal;
use PKP\core\JSONMessage;
use PKP\core\PKPApplication;
use PKP\file\TemporaryFileManager;
use Exception;
use APP\core\Application;
use APP\plugins\generic\clamav\ClamavSettingsForm;
use APP\plugins\generic\clamav\ClamavVersionHandler;
use APP\template\TemplateManager;

class ClamScanFailureException extends Exception {};

class ClamavPlugin extends GenericPlugin {
	const TYPE_SOCKET = 'socket';
	const TYPE_EXECUTABLE = 'executable';
	const TIMEOUT_DEFAULT = 30;
	const UNSCANNED_DEFAULT = 'allow';
	const UNSCANNED_ALLOW = 'allow';
	const UNSCANNED_BLOCK = 'block';

	/**
	 * Called as a plugin is registered to the registry
	 * @param $category String Name of category plugin was registered to
	 * @return boolean True iff plugin initialized successfully; if false,
	 * 	the plugin will not be registered.
	 */
	function register($category, $path, $mainContextId = NULL) {
		$success = parent::register($category, $path, $mainContextId);
		if (!Config::getVar('general', 'installed') || defined('RUNNING_UPGRADE'))
			return true;
		if ($success && $this->getEnabled()) {
			// Enable Clam AV's preprocessing of uploaded files
			Hook::add('SubmissionFile::validate', array($this, 'clamscanHandleUpload'));
			// Create handler for AJAX call
			Hook::add('LoadHandler', array($this, 'setPageHandler'));
		}
		return $success;
	}

	/**
	 * Get the display name of this plugin.
	 * @return String
	 */
	function getDisplayName() {
		return __('plugins.generic.clamav.displayName');
	}

	/**
	 * Get a description of the plugin.
	 * @return String
	 */
	function getDescription() {
		return __('plugins.generic.clamav.description');
	}

	/**
	 * Site-wide plugins should override this function to return true.
	 *
	 * @return boolean
	 */
	function isSitePlugin() {
		return true;
	}

	/**
	 * @copydoc Plugin::getActions()
	 */
	function getActions($request, $verb) {
		$router = $request->getRouter();
		return array_merge(
				$this->getEnabled() ? array(
			new LinkAction(
					'settings', new AjaxModal(
					$router->url($request, null, null, 'manage', null, array('verb' => 'settings', 'plugin' => $this->getName(), 'category' => 'generic')), $this->getDisplayName()
					), __('manager.plugins.settings'), null
			),
				) : array(), parent::getActions($request, $verb)
		);
	}

	/**
	 * @copydoc Plugin::manage()
	 */
	function manage($args, $request) {
		switch ($request->getUserVar('verb')) {
			case 'settings':
				$context = Application::get()->getRequest()->getContext();
				if (!$context) {
					return false;
				}
				$contextID = $context->getId();

				$templateMgr = TemplateManager::getManager($request);
				
				$templateMgr->registerPlugin('function','plugin_url', array($this, 'smartyPluginUrl'));

				$form = new ClamavSettingsForm($this, $contextID);
				
				if ($request->getUserVar('save')) {
					$form->readInputData();
					if ($form->validate()) {
						$form->execute();
						return new JSONMessage(true);
					}
				} else {
					$form->initData($request);
				}
 				return new JSONMessage(true, $form->fetch($request));

			default:
				assert(false);
				return false;
		}
		return parent::manage($args, $request);
	}

	/**
	 * @copydoc PKPPlugin::getTemplatePath
	 */
	function getTemplatePath($inCore = false) {
		return parent::getTemplatePath($inCore);
	}

	/**
	 * Get the clam version
	 * @param $path string Optional path to check. If not provided, the current setting value is used.
	 * @param $type string Type of connection to be used: executable or socket.
	 * @return string
	 * */
	function getClamVersion($path = '', $type=self::TYPE_EXECUTABLE) {
		if ($path === '') {
			$path = $this->getSetting(PKPApplication::CONTEXT_SITE, 'clamavPath');
		}
		if ($type === self::TYPE_EXECUTABLE && !empty($path) && is_executable($path)) {
			$version = exec($path . ' --version');
			if (preg_match('/^ClamAV (.+)/', $version, $matches)) {
				return $matches[1];
			}
		} else if ($type === self::TYPE_SOCKET && !empty($path)) {
			$output = '';
			$errno = 0;
			$errorMessage = "";
			
			$clamDaemon = stream_socket_client("$path", $errno, $errorMessage);

			if ($clamDaemon) {
				try {
					// get version of clamd
					// \0 is null character.
					$this->_clamDaemonWrite($clamDaemon, "zVERSION\0");
					stream_set_blocking($clamDaemon, false);
					$output = $this->_clamDaemonShortPolling($clamDaemon);
				} catch (ClamScanFailureException $e) {
					return '';
				} finally {
					fclose($clamDaemon);
				}
				if (preg_match('/^ClamAV (.+)/', $output, $matches)) {
					return $matches[1];
				}
			}

		}
		return '';
	}

	/**
	 * Private helper method to scan a file using the clamscan executable, returning a virus message if matched
	 * @param $uploadedFile string Path to the uploaded file in OJS's files directory
	 * @throws ClamScanFailureException
	 * @return boolean|string
	 */
	function _clamscanFile($uploadedFile) {
		if ($this->getClamVersion() && !empty($uploadedFile)) {
			$output = "";
			$exitCode = "";
			$clamAVPath = $this->getSetting(PKPApplication::CONTEXT_SITE, 'clamavPath');
			$scan = exec($clamAVPath . ' --no-summary -i ' . escapeshellarg($uploadedFile), $output, $exitCode);
			//process the result
			switch ($exitCode) {
				//clean
				case 0:
					return false;
				//virus found!
				case 1:
					preg_match('/:(.*)/', $output[0] ?? '', $matches);
					return trim($matches[1] ?? 'unknown');
				//failed to scan
				case 2:
				default:
			}
		}
		throw new ClamScanFailureException("ClamAV failed to scan the file");
	}

	/**
	 * Private helper method to scan a file using the clamav daemon
	 * @param $uploadedFile string The path to the file to be scanned
	 * @throws ClamScanFailureException
	 * @return boolean|string False if the file is clean, otherwise the virus signature name
	 */
	function _clamDaemonFile($uploadedFile) {
		$clamavSocketPath = $this->getSetting(PKPApplication::CONTEXT_SITE, 'clamavSocketPath');
		$maxInstreamSize = 1024; // TODO: need to universalize this based on a plugin setting
		$errno = 0;
		$errorMessage = "";

		// open file for reading in binary mode
		$tmpFile = fopen($uploadedFile, 'rb');
		if (!$tmpFile) {
			throw new ClamScanFailureException("ClamAV Daemon failed to open the file");
		}
		// stream_socket_client() seems to be preferred over older socket
		// connections nowadays
		$clamDaemon = stream_socket_client("$clamavSocketPath", $errno, $errorMessage);
		if (!$clamDaemon) {
			fclose($tmpFile);
			throw new ClamScanFailureException("ClamAV Daemon failed to connect: $errorMessage");
		}

		try {
			// begin IDSESSION with clamd. z prefix indicates null delimiter.
			// \0 is null character.
			$this->_clamDaemonWrite($clamDaemon, "zIDSESSION\0");

			/*
			 * INSTREAM begins data stream for virus scanning. Data is sent
			 * in chunks, with format <length><data> where <length> is the size
			 * of the following data in bytes expressed as a 4-byte unsigned
			 * integer in network byte order.
			 *
			 * We're using pack() to generate the big-endian-formatted numbers.
			 *
			 * The data is sent in blocking mode so that no chunk is dropped when
			 * the socket buffer is full. The reply is then read in non-blocking
			 * mode, managed by _clamDaemonShortPolling().
			 */
			$this->_clamDaemonWrite($clamDaemon, "zINSTREAM\0");

			while (!feof($tmpFile)) {
				$data = fread($tmpFile, $maxInstreamSize);
				if ($data === false) {
					throw new ClamScanFailureException("ClamAV Daemon failed to read the file");
				}
				$this->_clamDaemonWrite($clamDaemon, pack("N", strlen($data)).$data);
			}
			// terminating INSTREAM with zero-length chunk
			$this->_clamDaemonWrite($clamDaemon, pack("N", 0));

			stream_set_blocking($clamDaemon, false);

			// wait for output
			$output = $this->_clamDaemonShortPolling($clamDaemon);

			// closing IDSESSION
			$this->_clamDaemonWrite($clamDaemon, "zEND\0");
		} finally {
			fclose($tmpFile);
			fclose($clamDaemon);
		}

		// Replies within an IDSESSION are prefixed with the request id, e.g. "1: stream: OK"
		if (preg_match('/^\d+: stream: OK$/', $output)) {
			return false;
		}
		if (preg_match('/^\d+: stream: (.+) FOUND$/', $output, $matches)) {
			return $matches[1];
		}
		throw new ClamScanFailureException("ClamAV Daemon failed to scan the file: $output");
	}

	/**
	 * Private helper method to write all data to a clamd socket
	 * @param $socket stream resource The streaming socket resource, in blocking mode.
	 * @param $data string The data to write.
	 * @throws ClamScanFailureException
	 */
	function _clamDaemonWrite($socket, $data) {
		$length = strlen($data);
		$written = 0;
		while ($written < $length) {
			$bytes = fwrite($socket, substr($data, $written));
			if ($bytes === false || $bytes === 0) {
				throw new ClamScanFailureException("ClamAV Daemon connection failed while sending data");
			}
			$written += $bytes;
		}
	}

	/**
	 * Private helper method to manage short polling a socket and return output
	 * @param $socket stream resource The streaming socket resource, in non-blocking mode.
	 * @param $delay int Time between short polls, measured in nanoseconds
	 * @throws ClamScanFailureException
	 * @return string The clamd reply without its null terminator
	 */
	function _clamDaemonShortPolling($socket, $delay = 100000000) {
		// author's note: cludge cludge cludge cludge. TODO: look into long polling for unix sockets?
		$output = "";
		$timeout = (int) $this->getSetting(PKPApplication::CONTEXT_SITE, 'clamavSocketTimeout');
		$intervals = (int) ceil($timeout * 1000000000 / $delay);

		for ($i = 0; $i < $intervals; $i++) {
			// sleep() does not accept fractional seconds and usleep uses a surprising amount of CPU, leaving us with time_nanosleep().
			time_nanosleep(0, $delay);
			$chunk = stream_get_contents($socket);
			if ($chunk === false) {
				throw new ClamScanFailureException("ClamAV Daemon connection failed while reading the reply");
			}
			$output .= $chunk;
			// with the z prefix, clamd terminates each reply with a null character
			$end = strpos($output, "\0");
			if ($end !== false) {
				return substr($output, 0, $end);
			}
		}
		throw new ClamScanFailureException("ClamAV failed to scan the file");
	}

	/**
	 * Hook callback: scan an uploaded file with ClamAV
	 * @see \PKP\submissionFile\Repository::validate()
	 * @param string $hookName
	 * @param array $args [&$errors, $object, $props, $allowedLocales, $submissionLocale]
	 *   - $errors array passed by reference; add key/value pairs to block file submission
	 *   - $props array new/updated properties including fileId
	 */

	function clamscanHandleUpload($hookName, $args) {
		$errors =& $args[0];
		$props  = $args[2];
		//scan for viruses if file exists
		$fileId = $props['fileId'] ?? null;
		if (!$fileId) {
			return false;
		}

		$file = app()->get('file')->get($fileId);
		if (!$file) {
			return false;
		}

		$filesDir = \PKP\config\Config::getVar('files', 'files_dir');
		$absolutePath = rtrim($filesDir, '/') . '/' . $file->path;

		if (!file_exists($absolutePath)) {
			return false;
		}
		//If using ClamAV daemon 
		$useSocket = $this->getSetting(\PKP\core\PKPApplication::CONTEXT_SITE, 'clamavUseSocket');

		try {
			if ($useSocket == true) {
				$virusName = $this->_clamDaemonFile($absolutePath);
			} else {
				$virusName = $this->_clamscanFile($absolutePath);
			}
		//if scanning fails, set error to block file submission unless the plugin is in permissive mode
		} catch (ClamScanFailureException  $e) {
			$allowUnscanned = $this->getSetting(\PKP\core\PKPApplication::CONTEXT_SITE, 'allowUnscannedFiles');
			if ($allowUnscanned !== self::UNSCANNED_ALLOW) {
				$errors['file'] = __(
					'plugins.generic.clamav.error'
				);
			}
			return false;
		}
		//If a virus is found, populate Submission::Validate's error array, blocking file submission
		if ($virusName !== false) {
			$errors['file'] = __(
				'plugins.generic.clamav.uploadBlocked',
				['threatname' => $virusName]
			);
			return false;
		}

		return false;
	}

	/**
	 * Route requests for the clam version to custom page handler
	 *
	 * @see PKPPageRouter::route()
	 * @param $hookName string
	 * @param $params array
	 */
	public function setPageHandler($hookName, $params) {
		$page = $params[0];
		$op = $params[1];
		$handler = $params[3];
		if ($this->getEnabled() && $page === 'clamav' && $op === 'clamavVersion') {
			$params[3] = new ClamavVersionHandler();
			return true;
		}
		return false;
	}
}

?>
