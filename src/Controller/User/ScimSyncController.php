<?php

declare(strict_types=1);

namespace App\Controller\User;

use App\Entity\Application\Enums\AlertTypes;
use App\Entity\User\Enums\UserRoles;
use App\Repository\Association\BodyRepository;
use App\Repository\Association\MemberRepository;
use App\Service\Scim\ScimSyncDispatcher;
use App\Service\Scim\ScimSyncLock;
use App\Service\Scim\ScimSyncStatusProvider;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

/**
 * The state of the SCIM sync and the pushes an administrator can ask for: the full sweep, one
 * account, or one body. The page only dispatches; handlers perform the SCIM requests on the
 * transport, so a button returns before the source responds.
 */
#[IsGranted(
    attribute: UserRoles::Admin->value,
    message: 'You are not allowed to manage the SCIM sync.',
)]
class ScimSyncController extends AbstractController
{
    public function __construct(
        private readonly ScimSyncDispatcher $dispatcher,
        private readonly ScimSyncStatusProvider $statusProvider,
        private readonly ScimSyncLock $syncLock,
        private readonly MemberRepository $memberRepository,
        private readonly BodyRepository $bodyRepository,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/admin/integrations/scim',
        name: 'admin/integrations/scim',
        methods: ['GET'],
    )]
    public function index(): Response
    {
        return $this->render(
            'user/admin/scim-sync.html.twig',
            [
                'status' => $this->statusProvider->status(),
                'bodies' => $this->bodyRepository->findAllForSyncSelect(),
            ],
        );
    }

    #[IsCsrfTokenValid(
        id: 'scim_sync_all',
        tokenKey: '_csrf_token',
    )]
    #[Route(
        path: '/admin/integrations/scim/sync-all',
        name: 'admin/integrations/scim/sync-all',
        methods: ['POST'],
    )]
    public function syncAll(): Response
    {
        $lockKey = $this->syncLock->acquire();
        if (null === $lockKey) {
            $this->addFlash(
                AlertTypes::Warning->value,
                $this->translator->trans('A full sync is already queued or running.'),
            );

            return $this->redirectToRoute('admin/integrations/scim');
        }

        try {
            $this->dispatcher->syncAll($lockKey);
        } catch (Throwable $throwable) {
            $this->syncLock->release($lockKey);

            throw $throwable;
        }

        $this->addFlash(
            AlertTypes::Success->value,
            $this->translator->trans('The full sync has been dispatched to the worker queue.'),
        );

        return $this->redirectToRoute('admin/integrations/scim');
    }

    #[IsCsrfTokenValid(
        id: 'scim_sync_user',
        tokenKey: '_csrf_token',
    )]
    #[Route(
        path: '/admin/integrations/scim/user',
        name: 'admin/integrations/scim/user',
        methods: ['POST'],
    )]
    public function syncUser(Request $request): Response
    {
        $lidnr = $request->request->getInt('lidnr');
        if (null === $this->memberRepository->find($lidnr)) {
            $this->addFlash(
                AlertTypes::Danger->value,
                $this->translator->trans(
                    'No member with membership number %lidnr%.',
                    ['%lidnr%' => $lidnr],
                ),
            );

            return $this->redirectToRoute('admin/integrations/scim');
        }

        $this->dispatcher->memberChanged($lidnr);

        $this->addFlash(
            AlertTypes::Success->value,
            $this->translator->trans(
                'The account of member %lidnr% has been dispatched to the worker queue.',
                ['%lidnr%' => $lidnr],
            ),
        );

        return $this->redirectToRoute('admin/integrations/scim');
    }

    #[IsCsrfTokenValid(
        id: 'scim_sync_body',
        tokenKey: '_csrf_token',
    )]
    #[Route(
        path: '/admin/integrations/scim/body',
        name: 'admin/integrations/scim/body',
        methods: ['POST'],
    )]
    public function syncBody(Request $request): Response
    {
        $foundationHash = (string) $request->request->get('body');
        $body = '' === $foundationHash
            ? null
            : $this->bodyRepository->findByFoundationHash($foundationHash);
        if (null === $body) {
            $this->addFlash(
                AlertTypes::Danger->value,
                $this->translator->trans('That body does not exist.'),
            );

            return $this->redirectToRoute('admin/integrations/scim');
        }

        if ($body->isAbrogated()) {
            $this->addFlash(
                AlertTypes::Danger->value,
                $this->translator->trans('That body is abrogated and is not synced.'),
            );

            return $this->redirectToRoute('admin/integrations/scim');
        }

        $this->dispatcher->syncBody($foundationHash);

        $this->addFlash(
            AlertTypes::Success->value,
            $this->translator->trans('The body has been dispatched to the worker queue.'),
        );

        return $this->redirectToRoute('admin/integrations/scim');
    }
}
