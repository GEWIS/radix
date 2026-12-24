<?php

declare(strict_types=1);

namespace App\Controller\User;

use App\Entity\User\Enums\UserRoles;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(
    attribute: UserRoles::Admin->value,
    message: 'You are not allowed to administer users.',
)]
#[Route(
    path: '/admin/users',
    name: 'admin/users/',
)]
class AdminController extends AbstractController
{
    #[Route(
        path: '',
        name: 'index',
    )]
    public function index(): Response
    {
        return $this->render('user/admin/index.html.twig');
    }

    /**
     * Security events in one list. It is not per account on purpose: the questions this list is for (where a
     * burst of failed sign-ins is coming from, whether a torn-down session happened to one member or to fifty) cannot
     * be asked of a per-account page.
     */
    #[Route(
        path: '/security-log',
        name: 'security-log',
    )]
    public function securityLog(): Response
    {
        return $this->render('user/admin/security-log.html.twig');
    }
}
