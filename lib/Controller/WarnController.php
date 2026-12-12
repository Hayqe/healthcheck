<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Controller;

use OCA\HealthCheck\AppInfo\Application;
use OCA\HealthCheck\Service\EarlyWarningService;
use OCA\HealthCheck\Service\Settings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/** Early Warning API. Works on the data of the logged-in user only; the user id never comes from the request. */
class WarnController extends Controller {
	public function __construct(IRequest $request, private IUserSession $session, private Settings $settings, private EarlyWarningService $warn, private LoggerInterface $logger) {
		parent::__construct(Application::APP_ID, $request);
	}

	private function run(callable $fn): JSONResponse {
		try {
			$u = $this->session->getUser();
			if ($u === null) {
				return new JSONResponse(['error' => 'unauthorized'], Http::STATUS_UNAUTHORIZED);
			}
			if (!$this->settings->userAllowed($u->getUID())) {
				return new JSONResponse(['error' => 'forbidden'], Http::STATUS_FORBIDDEN);
			}
			return new JSONResponse($fn($u->getUID()));
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(['error' => 'validation', 'fields' => [$e->getMessage()]], Http::STATUS_BAD_REQUEST);
		} catch (\Throwable $e) {
			$this->logger->error('Health Check early warning: ' . $e->getMessage(), ['app' => Application::APP_ID, 'exception' => $e]);
			return new JSONResponse(['error' => 'server_error'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	#[NoAdminRequired]
	public function get(): JSONResponse {
		return $this->run(fn ($uid) => $this->warn->view($uid));
	}

	#[NoAdminRequired]
	public function replay(): JSONResponse {
		return $this->run(fn ($uid) => $this->warn->replay($uid, $this->request->getParam('days', 90)));
	}

	#[NoAdminRequired]
	public function settings(): JSONResponse {
		return $this->run(function ($uid) {
			$bad = $this->warn->setPrefs($uid, $this->request->getParams());
			if ($bad !== []) {
				throw new \InvalidArgumentException($bad[0]);
			}
			return $this->warn->view($uid);
		});
	}
}
