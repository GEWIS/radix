<?php

declare(strict_types=1);

namespace App\Controller\Register;

use App\Attribute\Application\RendersOnSuccess;
use App\Controller\Application\RendersRejectedSubmissionTrait;
use App\Entity\Register\Enums\MemberFilter;
use App\Entity\Register\Enums\MembershipTypes;
use App\Entity\Register\Member;
use App\Form\Register\AuditNoteType;
use App\Form\Register\BulkMemberRenewalType;
use App\Form\Register\MemberEditType;
use App\Form\Register\MemberListsType;
use App\Form\SubmitButtons;
use App\Service\Register\Member as MemberService;
use App\Util\Pagination;
use App\ViewModel\Register\MemberProfile;
use App\ViewModel\Register\MemberSearchResult;
use Normalizer;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Contracts\Translation\TranslatorInterface;

use function array_filter;
use function array_map;
use function array_slice;
use function count;
use function is_string;
use function json_encode;
use function mb_stripos;
use function mb_strtolower;
use function min;
use function preg_replace;
use function Symfony\Component\Translation\t;
use function trim;

/**
 * Members: the overview and the searches behind it, the record of one member, and everything that acts on that record
 * without being an entity of its own: the Supremum opt-in, the mailing list subscriptions, and the batch of members
 * that needs attention.
 */
#[Route(path: '/members')]
final class MemberController extends AbstractMemberController
{
    use RendersRejectedSubmissionTrait;

    /**
     * How far ahead an expiring membership is worth acting on.
     */
    private const int EXPIRES_WITHIN_DAYS = 30;

    public function __construct(
        MemberService $memberService,
        private readonly TranslatorInterface $translator,
    ) {
        parent::__construct($memberService);
    }

    /**
     * The overview is a table the browser fills in while the secretary types, so the page itself is static and the two
     * searches below return JSON.
     */
    #[Route(
        path: '',
        name: 'member_index',
        methods: ['GET'],
    )]
    public function index(Request $request): Response
    {
        return $this->render(
            'register/member/index.html.twig',
            [
                'filters' => MemberFilter::cases(),
                'counts' => $this->memberService->overviewCounts(),
                'filter' => MemberFilter::tryFrom($request->query->getString('filter')) ?? MemberFilter::Everyone,
                'search' => $request->query->getString('search'),
            ],
        );
    }

    /**
     * The members that can still be picked for a decision.
     *
     * Returns JSON from behind sudo, so a grant that lapses while a decision is being composed gets the confirmation
     * page here instead of a result and the picker shows no results until the page is reloaded.
     */
    #[Route(
        path: '/searchFiltered',
        name: 'member_search_filtered',
        methods: ['GET'],
    )]
    public function searchFiltered(Request $request): JsonResponse
    {
        return $this->json($this->results($this->memberService->searchFiltered($request->query->getString('q'))));
    }

    /**
     * The members whose membership is about to run out or whose record is incomplete, and what to do about each.
     */
    #[Route(
        path: '/attention-needed',
        name: 'member_attention_index',
        methods: ['GET'],
    )]
    public function attention(
        #[MapQueryParameter]
        string $search = '',
        #[MapQueryParameter]
        int $page = 1,
        #[MapQueryParameter]
        int $pageSize = Pagination::DEFAULT_PAGE_SIZE,
    ): Response {
        $data = $this->memberService->getMembersRequiringAttention(self::EXPIRES_WITHIN_DAYS);

        $search = trim($search);
        if ('' !== $search) {
            $needle = self::foldName($search);
            $data['rows'] = array_filter(
                $data['rows'],
                static fn (array $row): bool => false !== mb_stripos(
                    self::foldName($row['member']->getFullName()),
                    $needle,
                ),
            );
        }

        $pageSize = Pagination::pageSize($pageSize);
        $total = count($data['rows']);
        $totalPages = Pagination::totalPages(
            $total,
            $pageSize,
        );
        $page = min(
            Pagination::page($page),
            $totalPages,
        );

        $data['rows'] = array_slice(
            $data['rows'],
            ($page - 1) * $pageSize,
            $pageSize,
        );

        return $this->render(
            'register/member/attention-needed.html.twig',
            $data + [
                'search' => $search,
                'currentPage' => $page,
                'totalPages' => $totalPages,
                'totalCount' => $total,
                'pageSize' => $pageSize,
            ],
        );
    }

    /**
     * Lowercase without diacritics, so that a search without accents finds a name with them, as the register's
     * SQL-side unaccent searches do.
     */
    private static function foldName(
        string $value,
    ): string {
        $folded = preg_replace(
            '/\p{Mn}+/',
            '',
            Normalizer::normalize(
                $value,
                Normalizer::FORM_D,
            ) ?? $value,
        );

        return mb_strtolower(is_string($folded) ? $folded : $value);
    }

    /**
     * Renewing a batch of memberships at once.
     *
     * The page is a preview first and a change second: the numbers and the type are checked, and only the confirm
     * button applies them. The shortcuts on the attention overview link here with both already filled in, which
     * previews them without a submission of its own.
     */
    #[Route(
        path: '/bulk-renewal',
        name: 'member_bulk_renewal_index',
        methods: [
            'GET',
            'POST',
        ],
    )]
    #[RendersOnSuccess]
    public function bulkRenewal(Request $request): Response
    {
        $form = $this->createForm(
            BulkMemberRenewalType::class,
            [
                'memberIds' => $request->query->getString('memberIds'),
                'membershipType' => MembershipTypes::tryFrom($request->query->getString('membershipType')),
            ],
        );
        $form->handleRequest($request);

        // Numbers that did not survive the form are not worth previewing; the errors on the fields say why.
        $data = $form->isSubmitted() && !$form->isValid()
            ? null
            : $form->getData();

        $renewal = $this->memberService->bulkRenewal(
            $data['memberIds'] ?? '',
            $data['membershipType'] ?? null,
            SubmitButtons::clicked(
                $form,
                'intent',
            ),
        );
        $preview = $renewal['preview'];

        return $this->render(
            'register/member/bulk-renewal.html.twig',
            [
                'form' => $form,
                'result' => $renewal['result'],
                'preview_membership_type' => null === $preview ? null : $preview['membership_type']->value,
                'preview_valid_count' => $preview['valid_count'] ?? 0,
                // The preview is paginated over plain rows: the members on them are entities and a paginated
                // overview carries its rows as props, which do not carry entities.
                'preview_rows_json' => null === $preview
                    ? '[]'
                    : json_encode(
                        array_map(
                            static fn (array $row): array => [
                                'member_id' => $row['member_id'],
                                'has_member' => null !== $row['member'],
                                'member_name' => $row['member']?->getFullName(),
                                'last_type' => $row['member']?->getLastMembership()?->type,
                                'current_expiration' => $row['current_expiration'],
                                'new_expiration' => $row['new_expiration'],
                                'valid' => $row['valid'],
                                'executed' => $row['executed'],
                                'message' => $row['message'],
                            ],
                            $preview['rows'],
                        ),
                    ),
            ],
            // This action declares RendersOnSuccess, because both a preview and a completed renewal return this
            // page, so rejected membership numbers must set the status here.
            $this->rejectedSubmission($form),
        );
    }

    #[Route(
        path: '/{lidnr}',
        name: 'member_show',
        requirements: ['lidnr' => '\d+'],
        methods: [
            'GET',
            'POST',
        ],
    )]
    public function show(
        Request $request,
        int $lidnr,
    ): Response {
        $member = $this->memberService->getMember($lidnr);

        if (null === $member) {
            throw $this->createNotFoundException();
        }

        $guarded = $this->guardDeleted($member);

        if ($guarded instanceof Response) {
            return $guarded;
        }

        $noteForm = $this->createForm(AuditNoteType::class);
        $noteForm->handleRequest($request);

        if (
            $noteForm->isSubmitted()
            && $noteForm->isValid()
        ) {
            $this->memberService->addAuditNote(
                $member,
                $noteForm,
            );

            $this->addFlash(
                'success',
                t(
                    '%entity% has been added to %target%',
                    [
                        '%entity%' => t('Note'),
                        '%target%' => t('member'),
                    ],
                ),
            );

            return $this->redirectToRoute(
                'member_show',
                ['lidnr' => $lidnr],
            );
        }

        $profile = MemberProfile::fromMember(
            $member,
            $this->translator,
        );

        return $this->render(
            'register/member/show.html.twig',
            [
                'member' => $profile->member,
                'membership_ends_on' => $profile->membershipEndsOn,
                'can_change_membership_type' => $profile->canChangeMembershipType,
                'can_extend' => $profile->canExtend,
                'new_expiration' => $profile->canExtend
                    ? $this->memberService->getExtendedExpiration($member)
                    : null,
                'can_remove' => $this->memberService->canRemove($member),
                'notes' => $profile->notes,
                'note_form' => $noteForm,
            ],
        );
    }

    #[Route(
        path: '/{lidnr}/edit',
        name: 'member_edit',
        requirements: ['lidnr' => '\d+'],
        methods: [
            'GET',
            'POST',
        ],
    )]
    public function edit(
        Request $request,
        int $lidnr,
    ): Response {
        $member = $this->resolveMember($lidnr);

        if ($member instanceof Response) {
            return $member;
        }

        $form = $this->createForm(
            MemberEditType::class,
            $member,
        );
        $form->handleRequest($request);

        if (
            $form->isSubmitted()
            && $form->isValid()
        ) {
            $this->memberService->edit(
                $member,
                $form,
            );

            $this->addFlash(
                'success',
                t(
                    'Change(s) of %entity% have been saved!',
                    ['%entity%' => t('member')],
                ),
            );

            return $this->redirectToRoute(
                'member_show',
                ['lidnr' => $lidnr],
            );
        }

        return $this->render(
            'register/member/edit.html.twig',
            [
                'form' => $form,
                'member' => $member,
            ],
        );
    }

    #[Route(
        path: '/{lidnr}/delete',
        name: 'member_delete',
        requirements: ['lidnr' => '\d+'],
        methods: ['POST'],
    )]
    #[IsCsrfTokenValid(
        new Expression("'member_delete-' ~ args['lidnr']"),
        tokenKey: '_csrf_token',
    )]
    public function delete(int $lidnr): Response
    {
        $member = $this->resolveMember($lidnr);

        if ($member instanceof Response) {
            return $member;
        }

        $this->memberService->remove($member);

        $this->addFlash(
            'success',
            t(
                'Succesfully deleted %entity%!',
                ['%entity%' => t('member')],
            ),
        );

        return $this->redirectToRoute('member_index');
    }

    /**
     * Whether a member receives the Supremum. The three answers (yes, no, and "not stated") are three routes rather
     * than a value in the path, so that the member page can post to each of them directly.
     */
    #[Route(
        path: '/{lidnr}/supremum',
        name: 'member_supremum_reset',
        requirements: ['lidnr' => '\d+'],
        defaults: ['value' => ''],
        methods: ['POST'],
    )]
    #[Route(
        path: '/{lidnr}/supremum/optin',
        name: 'member_supremum_optin',
        requirements: ['lidnr' => '\d+'],
        defaults: ['value' => 'optin'],
        methods: ['POST'],
    )]
    #[Route(
        path: '/{lidnr}/supremum/optout',
        name: 'member_supremum_optout',
        requirements: ['lidnr' => '\d+'],
        defaults: ['value' => 'optout'],
        methods: ['POST'],
    )]
    #[IsCsrfTokenValid(
        new Expression("'member_supremum-' ~ args['lidnr']"),
        tokenKey: '_csrf_token',
    )]
    public function supremum(
        int $lidnr,
        string $value,
    ): Response {
        $member = $this->resolveMember($lidnr);

        if ($member instanceof Response) {
            return $member;
        }

        $this->memberService->setSupremum(
            $member,
            $value,
        );

        return $this->redirectToRoute(
            'member_show',
            ['lidnr' => $lidnr],
        );
    }

    /**
     * The mailing lists one member is subscribed to.
     */
    #[Route(
        path: '/{lidnr}/edit/lists',
        name: 'member_lists_edit',
        requirements: ['lidnr' => '\d+'],
        methods: [
            'GET',
            'POST',
        ],
    )]
    public function lists(
        Request $request,
        int $lidnr,
    ): Response {
        $member = $this->resolveMember($lidnr);

        if ($member instanceof Response) {
            return $member;
        }

        if ($this->memberService->isMailingListSyncLocked()) {
            return $this->render(
                'register/member/mailinglist-sync-status.html.twig',
                ['member' => $member],
            );
        }

        $form = $this->createForm(
            MemberListsType::class,
            null,
            ['member' => $member],
        );
        $form->handleRequest($request);

        if (
            $form->isSubmitted()
            && $form->isValid()
        ) {
            // A sync that started while the page was open takes precedence, and the subscriptions are left alone.
            if (
                null !== $this->memberService->subscribeLists(
                    $member,
                    $form,
                )
            ) {
                $this->addFlash(
                    'success',
                    t(
                        'Change(s) of %entity% have been saved!',
                        ['%entity%' => t('mailing list subscriptions')],
                    ),
                );

                return $this->redirectToRoute(
                    'member_show',
                    ['lidnr' => $lidnr],
                );
            }

            $this->addFlash(
                'danger',
                t(
                    'Could not save change(s) of %entity%!',
                    ['%entity%' => t('mailing list subscriptions')],
                ),
            );
        }

        return $this->render(
            'register/member/lists.html.twig',
            [
                'form' => $form,
                'member' => $member,
            ],
        );
    }

    /**
     * @param Member[] $members
     *
     * @return MemberSearchResult[]
     */
    private function results(array $members): array
    {
        return array_map(
            fn (Member $member): MemberSearchResult => MemberSearchResult::fromMember(
                $member,
                $this->generateUrl(
                    'member_show',
                    ['lidnr' => $member->lidnr],
                ),
            ),
            $members,
        );
    }
}
