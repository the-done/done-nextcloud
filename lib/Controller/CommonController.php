<?php

/**
 * SPDX-FileCopyrightText: 2025 The Done contributors
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace OCA\Done\Controller;

use OCA\Done\AppInfo\Application;
use OCA\Done\Demo\DemoModuleService;
use OCA\Done\Models\Dictionaries\GlobalRolesModel;
use OCA\Done\Models\PermissionsEntitiesModel;
use OCA\Done\Models\RolesPermissionsModel;
use OCA\Done\Models\TimesLogModel;
use OCA\Done\Models\TimesModel;
use OCA\Done\Models\UserModel;
use OCA\Done\Models\UsersGlobalRolesModel;
use OCA\Done\Models\UsersRolesInProjectsModel;
use OCA\Done\Modules\Agreement\Model\AgreementSchemeApproversModel;
use OCA\Done\Modules\BaseModuleService;
use OCA\Done\Service\VacationViewerAccess;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\Server;

class CommonController extends BaseController
{
    /**
     * Return a report attachment through the same authorization as the module API.
     */
    #[NoAdminRequired]
    public function downloadMatrix(IRequest $request): Http\DataDownloadResponse | JSONResponse
    {
        $response = Server::get(ModulesController::class)->handleModuleRequest('reports', 'exportMatrix', $request);

        if ($response->getStatus() !== Http::STATUS_OK) {
            return $response;
        }
        $data = $response->getData();

        if (!\is_array($data) || !isset($data['content'], $data['filename'], $data['mime'])
            || !\is_string($data['content']) || !\is_string($data['filename']) || !\is_string($data['mime'])
            || ($content = base64_decode($data['content'], true)) === false) {
            return new JSONResponse(['error' => 'Invalid report attachment'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }

        return new Http\DataDownloadResponse(
            $content,
            $data['filename'],
            $data['mime']
        );
    }

    #[NoCSRFRequired]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/')]
    public function index(): RedirectResponse | TemplateResponse
    {
        $appId = Application::APP_ID;
        $currentUserObj = $this->userSession->getUser();

        if (!$currentUserObj instanceof IUser) {
            $urlGenerator = Server::get(IURLGenerator::class);
            $redirectUrl = $urlGenerator->linkToRoute('done.common.index');

            return new RedirectResponse(
                $urlGenerator->linkToRouteAbsolute(
                    'core.login.showLoginForm',
                    ['redirect_url' => $redirectUrl]
                )
            );
        }

        \OCP\Util::addStyle($appId, 'main');

        $currentUserUid = $currentUserObj->getUID();
        $currentUser = (new UserModel())->getUserByUuid($currentUserUid);
        $currentUserId = $currentUser['id'] ?? null;

        $vacationViewer = !$currentUserId && VacationViewerAccess::available()
            && VacationViewerAccess::allowsPage($this->request->getPathInfo());

        if ($vacationViewer && VacationViewerAccess::isEntryPage($this->request->getPathInfo())) {
            return new RedirectResponse(rtrim($this->url->linkToRoute('done.common.index'), '/') . '/vacations/requests');
        }

        if ($currentUserId || $vacationViewer) {
            \OCP\Util::addScript($appId, 'main');
            \OCP\Util::addTranslations($appId);
        } else {
            $l = Server::get(\OCP\L10N\IFactory::class)->get('done');
            \OC_Template::printErrorPage(
                '403',
                $l->t('Not enough permissions'),
                403
            );
        }

        return new TemplateResponse($appId, 'app/app', [
            'l' => $this->translateService->l10n,
        ]);
    }

    /**
     * Serves the SPA shell for the admin-only Pro version screen.
     *
     * The Pro settings page must not be reachable by a non-admin, even by direct
     * URL. For a non-admin we still boot the SPA (so the in-app 404 view renders)
     * but return HTTP 404 so the response itself reads as not found.
     */
    #[NoCSRFRequired]
    #[NoAdminRequired]
    public function proIndex(): RedirectResponse | TemplateResponse
    {
        $response = $this->index();
        $currentUserObj = $this->userSession->getUser();

        if ($response instanceof TemplateResponse
            && $currentUserObj instanceof IUser
            && !$this->groupManager->isAdmin($currentUserObj->getUID())) {
            $response->setStatus(Http::STATUS_NOT_FOUND);
        }

        return $response;
    }

    /**
     * Get user statistics
     *
     * @return JSONResponse
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function getUserStatistics(IRequest $request): JSONResponse
    {
        $dateFrom = $request->getParam('date_from');
        $dateTo = $request->getParam('date_to');
        $projects = $request->getParam('projects');
        $task = $request->getParam('task', '');

        if (!\is_string($task)) {
            return new JSONResponse(['message' => 'Task must be a string'], Http::STATUS_BAD_REQUEST);
        }

        if (empty($dateFrom) || empty($dateTo)) {
            return new JSONResponse(
                [
                    'message' => $this->translateService->getTranslate('Select interval'),
                ],
                Http::STATUS_BAD_REQUEST
            );
        }

        $userId = $this->userService->getCurrentUserId();

        return new JSONResponse(
            $this->userService->getUserStatistics($dateFrom, $dateTo, $userId, $projects ?? [], trim($task)),
            Http::STATUS_OK
        );
    }

    /**
     * Create report
     *
     * @return JSONResponse
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function saveUserTimeInfo(
        IRequest $request
    ): JSONResponse {
        $data = $request->getParam('data');
        $syncExternal = \is_array($data) && !empty($data['sync_external']);
        $currentUserObj = $this->userSession->getUser();
        $currentUserUid = $currentUserObj?->getUID();
        $currentUser = (new UserModel())->getUserByUuid($currentUserUid);

        if (empty($currentUser)) {
            return new JSONResponse(
                [
                    'message' => $this->translateService->getTranslate('Internal user is missing'),
                ],
                Http::STATUS_BAD_REQUEST
            );
        }

        $timesModel = new TimesModel();
        $data['user_id'] = $currentUser['id'];
        $data['status_id'] = TimesModel::SENT;

        [$data, $errors] = $timesModel->validateData(
            $data,
            true,
            $data['is_downtime'] ? ['description'] : []
        );

        if (!empty($errors)) {
            return new JSONResponse(
                [
                    'error_type' => 'validation',
                    'message'    => $errors,
                ],
                Http::STATUS_BAD_REQUEST
            );
        }

        $slug = $timesModel->addData($data);

        if ($slug) {
            if (class_exists(\OCA\Done\Modules\HulyIntegration\Service\HulyService::class)) {
                \OCA\Done\Modules\HulyIntegration\Service\HulyService::getInstance()
                    ->onTimeCreated($slug, $data + ['sync_external' => $syncExternal]);
            }

            return new JSONResponse(
                [
                    'message' => $this->translateService->getTranslate('Report added successfully'),
                    'slug'    => $slug,
                ],
                Http::STATUS_OK
            );
        }

        return new JSONResponse(
            [
                'message' => $this->translateService->getTranslate('An error occurred while creating the report'),
            ],
            Http::STATUS_BAD_REQUEST
        );
    }

    /**
     * Edit report
     *
     * @return JSONResponse
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function editUserTimeInfo(IRequest $request): JSONResponse
    {
        $data = $request->getParam('data');
        $slug = $request->getParam('slug');

        $timesModel = new TimesModel();
        [$data, $errors] = $timesModel->validateData($data);

        if (!empty($errors)) {
            return new JSONResponse(
                [
                    'error_type' => 'validation',
                    'message'    => $errors,
                ],
                Http::STATUS_BAD_REQUEST
            );
        }

        $timesModel->update($data, $slug);

        if (class_exists(\OCA\Done\Modules\HulyIntegration\Service\HulyService::class)) {
            \OCA\Done\Modules\HulyIntegration\Service\HulyService::getInstance()
                ->onTimeUpdated($slug, $data);
        }

        return new JSONResponse(
            [
                'message' => $this->translateService->getTranslate('Report saved successfully'),
                'data'    => $data,
            ],
            Http::STATUS_OK
        );
    }

    /**
     * Edit report sorting
     *
     * @return JSONResponse
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function editReportSort(IRequest $request): JSONResponse
    {
        $sort = $request->getParam('sort');
        $slug = $request->getParam('slug');

        $timesModel = new TimesModel();
        $reportId = $timesModel->getItemIdBySlug($slug);

        if (empty($reportId)) {
            return new JSONResponse(
                [
                    'message' => $this->translateService->getTranslate('No data to save'),
                ],
                Http::STATUS_BAD_REQUEST
            );
        }

        $timesModel->update(['sort' => ($sort ?? 0)], $reportId);

        return new JSONResponse(
            [
                'message' => $this->translateService->getTranslate('Report sorting saved'),
            ],
            Http::STATUS_OK
        );
    }

    /**
     * Multiple edit report sorting
     *
     * @return JSONResponse
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function editReportSortMultiple(IRequest $request): JSONResponse
    {
        $data = $request->getParam('data');

        if (empty($data)) {
            return new JSONResponse(
                [
                    'message' => $this->translateService->getTranslate('No data to save'),
                ],
                Http::STATUS_BAD_REQUEST
            );
        }

        $timesModel = new TimesModel();

        foreach ($data as $item) {
            if (empty($item['sort']) || empty($item['slug'])) {
                continue;
            }

            $timesModel->update(['sort' => $item['sort']], $item['slug']);
        }

        return new JSONResponse(
            [
                'message' => $this->translateService->getTranslate('Report sorting saved'),
            ],
            Http::STATUS_OK
        );
    }

    /**
     * Delete report
     *
     * @return JSONResponse
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function deleteUserTimeInfo(IRequest $request): JSONResponse
    {
        $slug = $request->getParam('slug');

        if (empty($slug)) {
            return new JSONResponse(
                [
                    'message' => $this->translateService->getTranslate('An error occurred while deleting'),
                ],
                Http::STATUS_BAD_REQUEST
            );
        }

        $timesModel = new TimesModel();
        $record = $timesModel->getItemByFilter(['id' => $slug]);
        $timesModel->delete($slug);

        if (\is_array($record) && class_exists(\OCA\Done\Modules\HulyIntegration\Service\HulyService::class)) {
            \OCA\Done\Modules\HulyIntegration\Service\HulyService::getInstance()
                ->onTimeDeleted($record);
        }

        return new JSONResponse(
            [
                'message' => $this->translateService->getTranslate('Report deleted'),
            ],
            Http::STATUS_OK
        );
    }

    /**
     * Get report
     *
     * @return JSONResponse
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function getUserTimeInfo(IRequest $request): JSONResponse
    {
        $slug = $request->getParam('slug');

        if (empty($slug)) {
            return new JSONResponse(
                [
                    'message' => $this->translateService->getTranslate('An error occurred while retrieving the report'),
                ],
                Http::STATUS_BAD_REQUEST
            );
        }

        return new JSONResponse(
            (new TimesModel())->getItemByFilter(['id' => $slug]),
            Http::STATUS_OK
        );
    }

    /**
     * Who may manage approval schemes (schemes, lines, approvers, assignments): a login admin,
     * the Done ADMIN role or the "View settings" right. Being an approver is not enough.
     *
     * @param array<string, bool> $rights the user's common rights (GlobalRolesModel::CAN_* => bool)
     */
    public static function canManageAgreementSchemes(bool $isNcAdmin, bool $isDoneAdmin, array $rights): bool
    {
        return self::isSettingsManager($isNcAdmin, $isDoneAdmin, $rights);
    }

    /**
     * Who may open the approval requests pages: approvers, and managers (who see every request
     * there). The returned isApprover flag (vacation form employee picker) is not affected.
     *
     * @param array<string, bool> $rights
     */
    public static function canReadAgreement(bool $isApprover, bool $isNcAdmin, bool $isDoneAdmin, array $rights): bool
    {
        return $isApprover || self::isSettingsManager($isNcAdmin, $isDoneAdmin, $rights);
    }

    /**
     * Who may edit or cancel any vacation (HR), besides its employee and author: a login admin,
     * the Done ADMIN role or the "View settings" right. Plain approvers may not.
     *
     * @param array<string, bool> $rights the user's common rights (GlobalRolesModel::CAN_* => bool)
     */
    public static function canManageVacations(bool $isNcAdmin, bool $isDoneAdmin, array $rights): bool
    {
        return self::isSettingsManager($isNcAdmin, $isDoneAdmin, $rights);
    }

    /**
     * @param array<string, bool> $rights
     */
    private static function isSettingsManager(bool $isNcAdmin, bool $isDoneAdmin, array $rights): bool
    {
        return $isNcAdmin || $isDoneAdmin || ($rights[GlobalRolesModel::CAN_READ_SETTINGS] ?? false) === true;
    }

    /**
     * Get user permissions
     *
     * @return JSONResponse
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function getPermissions(IRequest $request): JSONResponse
    {
        $input = $request->getParams();

        $userSlug = $input['slug'] ?? null;

        $defaultRights = GlobalRolesModel::getUsersDefaultRights();
        $currentUserObj = $this->userSession->getUser();

        if (!$currentUserObj && empty($userSlug)) {
            return new JSONResponse(
                [
                    'common' => $defaultRights,
                    'fields' => [],
                ],
                Http::STATUS_OK
            );
        }

        $currentUserUid = $currentUserObj->getUID();
        $isAdmin = $this->groupManager->isAdmin($currentUserUid);
        $userModel = new UserModel();
        $viewer = $userModel->getUserByUuid($currentUserUid);

        // Derive viewer status from the session, never from a requested employee slug.
        if (empty($viewer['id']) && VacationViewerAccess::available()) {
            return new JSONResponse([
                'common' => array_merge($defaultRights, [
                    'isVacationViewer'   => true,
                    'canManageVacations' => false,
                    'isApprover'         => false,
                ]),
                'fields'        => [],
                'isOfficer'     => false,
                'isFinance'     => false,
                'isApprover'    => false,
                'currentUserId' => null,
            ]);
        }

        if (!empty($userSlug)) {
            $userId = $userModel->getItemIdBySlug($userSlug);
        } else {
            $currentUser = $userModel->getUserByUuid($currentUserUid);
            $userId = $currentUser['id'] ?? null;
        }

        if (!$userId && $isAdmin) {
            $userId = $userModel->addFirstUser($currentUserUid);
        }

        $globalRoles = $this->userService->getUserGlobalRoles($userId);

        $isDoneAdmin = \in_array(GlobalRolesModel::ADMIN, $globalRoles);

        $commonPermissions = $userId
            ? (new UsersGlobalRolesModel())->getRights($globalRoles)
            : $defaultRights;

        $fieldsPermissions = $userId ? (new RolesPermissionsModel())->getFieldsFullPermissions(
            ['global_role_id' => ['IN', $globalRoles]]
        ) : [];

        // Edit / cancel any vacation (HR); independent of the agreement module.
        $commonPermissions['canManageVacations'] = self::canManageVacations($isAdmin, $isDoneAdmin, $commonPermissions);

        $isApprover = false;

        if (BaseModuleService::moduleExists('agreement')) {
            $agreementSchemeApproversModel = new AgreementSchemeApproversModel();
            $isApprover = $isAdmin || $isDoneAdmin || $agreementSchemeApproversModel->isApprover(
                $userId
            );
            $commonPermissions['canReadAgreement'] = self::canReadAgreement(
                $isApprover,
                $isAdmin,
                $isDoneAdmin,
                $commonPermissions
            );
            $commonPermissions['canManageAgreementSchemes'] = self::canManageAgreementSchemes(
                $isAdmin,
                $isDoneAdmin,
                $commonPermissions
            );
        }

        $isFinance = \in_array(GlobalRolesModel::FINANCE, $globalRoles);

        if (DemoModuleService::isDemoVisibleForUser($globalRoles, $isAdmin)) {
            $activeDemo = DemoModuleService::activeDemoModules(DemoModuleService::simulatedDemoModules($request));
            $demoPerms = DemoModuleService::demoPermissions($activeDemo);

            foreach ($demoPerms as $k => $v) {
                $commonPermissions[$k] = $v;
            }

            if (\in_array('vacations', $activeDemo, true) || \in_array('agreement', $activeDemo, true)) {
                $isApprover = true;
            }

            if (\in_array('finances', $activeDemo, true)) {
                $isFinance = true;
            }
        }

        return new JSONResponse(
            [
                'common'        => $commonPermissions,
                'fields'        => $fieldsPermissions,
                'isOfficer'     => \in_array(GlobalRolesModel::OFFICER, $globalRoles),
                'isFinance'     => $isFinance,
                'isApprover'    => $isApprover,
                'currentUserId' => $userId,
            ],
            Http::STATUS_OK
        );
    }

    /**
     * Change report status
     *
     * @return JSONResponse
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function sendReportToNextStatus(IRequest $request): JSONResponse
    {
        $reportId = $request->getParam('reportId');
        $nextStatusId = (int)$request->getParam('nextStatusId');
        $comment = '';

        $timesModel = new TimesModel();
        $timesLogModel = new TimesLogModel();

        $currentStatusId = $timesModel->getCurrentStatusId($reportId);
        $availableStatuses = $timesModel->getAvailableNextStatuses($currentStatusId);

        if (!\in_array($nextStatusId, $availableStatuses)) {
            return new JSONResponse(
                [
                    'message' => $this->translateService->getTranslate('Unable to change status'),
                ],
                Http::STATUS_BAD_REQUEST
            );
        }

        $requirements = $timesModel->getRequirementsForNextStatus($nextStatusId);

        if ($requirements['comment'] ?? false) {
            $comment = $request->getParam('comment');

            if (empty($comment)) {
                return new JSONResponse(
                    [
                        'message' => $this->translateService->getTranslate('A comment is required'),
                    ],
                    Http::STATUS_BAD_REQUEST
                );
            }
        }

        $timesModel->update(['status_id' => $nextStatusId], $reportId);
        $timesLogModel->addData(
            [
                'report_id'  => $reportId,
                'status_id'  => $nextStatusId,
                'comment'    => $comment,
                'created_at' => (new \DateTimeImmutable()),
            ]
        );

        return new JSONResponse(
            [
                'message' => $this->translateService->getTranslate('Status changed successfully'),
            ],
            Http::STATUS_OK
        );
    }

    /**
     * Get projects user is assigned to
     *
     * @return JSONResponse
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function getUserProjects(): JSONResponse
    {
        $userId = $this->userService->getCurrentUserId();

        if (empty($userId)) {
            return new JSONResponse(
                [
                    'message' => $this->translateService->getTranslate('Not enough data to get projects'),
                ],
                Http::STATUS_BAD_REQUEST
            );
        }

        return new JSONResponse(
            (new UsersRolesInProjectsModel())->getUserProjects($userId),
            Http::STATUS_OK
        );
    }

    /**
     * Get projects user is assigned to, sorted by last usage
     *
     * @return JSONResponse
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function getUserProjectsForReport(): JSONResponse
    {
        $userId = $this->userService->getCurrentUserId();

        if (empty($userId)) {
            return new JSONResponse(
                [
                    'message' => $this->translateService->getTranslate('Not enough data to get projects'),
                ],
                Http::STATUS_BAD_REQUEST
            );
        }

        return new JSONResponse(
            (new UsersRolesInProjectsModel())->getUserProjectsForReport($userId),
            Http::STATUS_OK
        );
    }

    public function getTranslate(IRequest $request): JSONResponse
    {
        $key = $request->getParam('key');
        $options = $request->getParam('options');

        return new JSONResponse(
            $this->translateService->getTranslate($key, $options ?? []),
            Http::STATUS_OK
        );
    }

    /**
     * Get current user data
     *
     * @return JSONResponse
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function getMy(): JSONResponse
    {
        $userId = $this->userService->getCurrentUserId();
        $source = PermissionsEntitiesModel::USER_ENTITY;

        if (empty($userId) && $this->userSession->getUser() instanceof IUser && VacationViewerAccess::available()) {
            return new JSONResponse(['data' => [], 'slug' => null]);
        }

        if (empty($userId)) {
            return new JSONResponse(
                [
                    'message' => $this->translateService->getTranslate('Not enough data'),
                ],
                Http::STATUS_BAD_REQUEST
            );
        }

        return new JSONResponse(
            [
                'data' => $this->entitiesService->getDataToViewEntity($source, $userId),
                'slug' => $userId,
            ],
            Http::STATUS_OK
        );
    }
}
