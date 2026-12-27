<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\MicrosoftLogin\MicrosoftLogin;
use App\MicrosoftLogin\MicrosoftLoginException;
use App\Security\AdminPermission;
use App\Service\Admin\AdminNavBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * M02: SuperAdmin saves the Microsoft (Azure, personal accounts) OAuth client and turns Hotmail/Outlook sign-in on or off.
 */
final class AdminMicrosoftLoginController extends AdminBaseController
{
    public function __construct(AdminNavBuilder $adminNavBuilder, private readonly MicrosoftLogin $microsoft)
    {
        parent::__construct($adminNavBuilder);
    }

    #[Route('/yonetim/microsoft-giris', name: 'app_admin_microsoft_login', methods: ['GET', 'POST'])]
    #[IsGranted(AdminPermission::ADMIN_PLATFORM_SETTINGS_MANAGE)]
    public function __invoke(Request $request): Response
    {
        $actor = $this->requireActorUser();
        if (!$this->isGranted('ROLE_SUPER_ADMIN')) {
            throw new AccessDeniedHttpException();
        }
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('admin_microsoft_login', $request->request->getString('_token'))) {
                throw new AccessDeniedHttpException('CSRF doğrulaması başarısız.');
            }
            try {
                $this->microsoft->save(
                    $actor,
                    $request->request->getString('current_password'),
                    '1' === $request->request->getString('enabled'),
                    $request->request->getString('client_id'),
                    $request->request->getString('client_secret'),
                );
                $this->addFlash('success', 'Hotmail/Outlook ile giriş ayarı kaydedildi.');
            } catch (MicrosoftLoginException $exception) {
                $this->addFlash('error', $exception->getMessage());
            }
            $redirect = $this->redirectToRoute('app_admin_microsoft_login', [], Response::HTTP_SEE_OTHER);
            $redirect->headers->set('Cache-Control', 'no-store, private');

            return $redirect;
        }
        $response = $this->renderAdmin('admin/microsoft_login.html.twig', [
            'settings' => $this->microsoft->settings(),
            'available' => $this->microsoft->isAvailable(),
            'redirect_uri' => $this->generateUrl('app_login_microsoft_callback', [], UrlGeneratorInterface::ABSOLUTE_URL),
        ]);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
