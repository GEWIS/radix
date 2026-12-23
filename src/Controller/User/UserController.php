<?php

declare(strict_types=1);

namespace App\Controller\User;

use LogicException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

#[Route(
    path: '/user',
    name: 'user_',
)]
class UserController extends AbstractController
{
    #[Route(
        path: '/login',
        name: 'login',
    )]
    public function loginAction(AuthenticationUtils $authenticationUtils): Response
    {
        return $this->render(
            'user/login.html.twig',
            [
                'error' => $authenticationUtils->getLastAuthenticationError(),
            ],
        );
    }

    #[Route(
        path: '/logout',
        name: 'logout',
    )]
    public function logoutAction(): void
    {
        throw new LogicException(
            'This method can be blank - it will be intercepted by the logout key on your firewall.',
        );
    }
}
