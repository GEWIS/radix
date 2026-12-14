<?php

declare(strict_types=1);

namespace App\Controller\Application;

use App\Entity\Application\Enums\AlertTypes;
use App\Entity\Application\RevisionInterface;
use App\Entity\User\CompanyUser;
use App\Entity\User\User;
use App\Security\Application\RevisionVoter;
use App\Security\User\SudoVoter;
use App\ViewModel\Application\Review\ReviewBaseline;
use App\ViewModel\Application\Review\ReviewOutline;
use App\ViewModel\Application\Review\RevisionAudience;
use App\ViewModel\Application\RevisionActions;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function strval;
use function trim;

/**
 * The review screen itself, for every domain that has one: who may open it, what the decision buttons do, and how a
 * comment is left. What is being reviewed, how it is laid out and where each decision sends the reader stay with the
 * domain, because those are the parts that genuinely differ.
 *
 * The same screen serves the reviewer and the author who submitted; which buttons appear is decided by the workflow
 * guards rather than here, so an author never has to be told apart from a reviewer in this code.
 */
abstract class AbstractRevisionReviewController extends AbstractRevisionController
{
    public const string SECTION_KEY = 'section';

    public const string BASELINE_KEY = 'against';

    /**
     * The template this domain renders its review screen with.
     */
    abstract protected function reviewTemplate(): string;

    /**
     * Everything the template needs beyond the revision, its predecessor, the decision form and whether the draft may
     * be discarded, which {@see self::renderReview()} supplies already.
     *
     * @return array<string, mixed>
     */
    abstract protected function reviewContext(
        RevisionInterface $revision,
        RevisionActions $actions,
    ): array;

    /**
     * Back to this revision's own review screen. The career module returns a different route per aggregate.
     */
    abstract protected function reviewResponse(RevisionInterface $revision): Response;

    /**
     * Who this domain's review screen is written for. An admin surface is opened by a reviewer deciding; the company
     * portal shows the same revision to the author who wrote it, and is told apart here rather than in the template.
     */
    protected function reviewAudience(): RevisionAudience
    {
        return RevisionAudience::ReviewerOnly;
    }

    /**
     * Opening a review screen is gated on being allowed to see it, and reviewers additionally on sudo. The path rule
     * has already been checked by the time this runs; this is kept because it is about who is looking at this revision
     * rather than about which address the screen is served at. A user who can only submit their own draft is never
     * required to sudo.
     */
    protected function assertMayReview(RevisionInterface $revision): void
    {
        $this->denyAccessUnlessGranted(
            RevisionVoter::VIEW,
            $revision,
        );

        if (
            !$this->isGranted(
                RevisionVoter::APPROVE,
                $revision,
            )
        ) {
            return;
        }

        $this->denyAccessUnlessGranted(SudoVoter::ATTRIBUTE);
    }

    /**
     * @param FormInterface<array<string, mixed>|null> $form the submitted form when re-rendering after an error
     */
    protected function renderReview(
        RevisionInterface $revision,
        ?FormInterface $form = null,
    ): Response {
        $actions = $this->revisionActions($revision);
        $form ??= $this->createDecisionForm($actions);
        $request = $this->requestStack->getCurrentRequest();

        $baseline = ReviewBaseline::resolve(
            $revision,
            strval($request?->query->get(self::BASELINE_KEY) ?? ''),
        );
        $previous = $baseline->revision;
        $sections = $this->revisionDescribers->describe(
            $revision,
            $previous,
        )->sectionsFor($this->reviewAudience());

        $section = ReviewOutline::sectionFor(
            $sections,
            strval($request?->query->get(self::SECTION_KEY) ?? ''),
        );
        $outline = ReviewOutline::of(
            $sections,
            null === $section ? '' : $section->key,
            $this->translator,
        );

        return $this->render(
            $this->reviewTemplate(),
            [
                'revision' => $revision,
                'previous' => $previous,
                'baseline' => $baseline,
                'sections' => $sections,
                'section' => $section,
                'outline' => $outline,
                'nextChange' => ReviewOutline::nextChangeAfter(
                    $sections,
                    $outline->activeKey,
                ),
                'decisionForm' => $form->createView(),
                'canDiscard' => $actions->isDiscardable,
                ...$this->reviewContext(
                    $revision,
                    $actions,
                ),
            ],
        );
    }

    /**
     * The whole decision round-trip: bind what was pressed, come back with the review screen on any error, apply it,
     * report what it did and send the reader on. Every domain does exactly this; the wording and the destinations are
     * the parts that differ, and they are supplied by the methods below.
     */
    protected function handleDecision(
        Request $request,
        RevisionInterface $revision,
        User|CompanyUser $actor,
    ): Response {
        $this->denyAccessUnlessGranted(
            RevisionVoter::VIEW,
            $revision,
        );

        $form = $this->createDecisionForm($this->revisionActions($revision))->handleRequest($request);

        // The clicked button names the transition; the form's validation groups make feedback mandatory for a
        // rejection or a request for changes. On any error the review screen comes back with it.
        if (
            !$form->isSubmitted()
            || !$form->isValid()
        ) {
            return $this->renderReview(
                $revision,
                $form,
            );
        }

        $transition = $this->applyDecision(
            $form,
            $revision,
            $actor,
        );
        if (null === $transition) {
            return $this->reviewResponse($revision);
        }

        $this->addFlash(
            AlertTypes::Success->value,
            $this->decisionFlash($transition),
        );

        return $this->decisionResponse(
            $revision,
            $transition,
        );
    }

    /**
     * The message shown to the reader about what the decision did, in this domain's words.
     */
    abstract protected function decisionFlash(string $transition): string;

    /**
     * Where a decision leaves the reader. Staying on the screen they decided from is the behaviour that needs no
     * knowledge of the domain, so it is the default; a queue to return to is not.
     */
    protected function decisionResponse(
        RevisionInterface $revision,
        string $transition,
    ): Response {
        return $this->reviewResponse($revision);
    }

    /**
     * Apply the decision the reader pressed, together with whatever they typed alongside it. Returns the transition
     * that was applied, or null when it could not be applied, in which case a flash already says why and the caller
     * should send the reader back to the review screen.
     *
     * @param FormInterface<array<string, mixed>|null> $form
     */
    protected function applyDecision(
        FormInterface $form,
        RevisionInterface $revision,
        User|CompanyUser $actor,
    ): ?string {
        $transition = $this->clickedTransition($form);

        if (
            !$this->revisionReviewService->canApply(
                $revision,
                $transition,
            )
        ) {
            $this->addFlash(
                AlertTypes::Warning->value,
                $this->translator->trans('That action is not available for this revision.'),
            );

            return null;
        }

        // Everything but the author's own submit is a reviewer action, so it needs a live sudo grant of its own.
        if ('submit' !== $transition) {
            $this->denyAccessUnlessGranted(SudoVoter::ATTRIBUTE);
        }

        $this->revisionReviewService->applyTransition(
            $revision,
            $actor,
            $transition,
            $this->decisionMessage($form),
        );

        return $transition;
    }

    /**
     * Throwing a draft away and pointing the aggregate back at what is live. Which aggregate it belongs to is the
     * revision's own responsibility, so only where the reader lands afterwards differs per domain.
     *
     * @param array<string, int|string|null> $routeParameters
     */
    protected function discardDraft(
        RevisionInterface $revision,
        string $route,
        array $routeParameters = [],
    ): Response {
        // Discarding a draft is editing it away, so it is gated exactly like editing: a Draft, by an owner or reviewer.
        $this->denyAccessUnlessGranted(
            RevisionVoter::EDIT,
            $revision,
        );

        // There must be something live to fall back to. The first draft of a brand-new aggregate has nothing behind
        // it, so discarding it would be a deletion, which is left to the stale-revision cleanup instead.
        if (!$this->revisionActions($revision)->isDiscardable) {
            $this->addFlash(
                AlertTypes::Warning->value,
                $this->translator->trans('This draft cannot be discarded.'),
            );

            return $this->reviewResponse($revision);
        }

        $this->revisionReviewService->discard($revision);

        $this->addFlash(
            AlertTypes::Success->value,
            $this->translator->trans($this->discardFlash()),
        );

        return $this->redirectToRoute(
            $route,
            $routeParameters,
        );
    }

    /**
     * What the success flash says when a draft is discarded. The domain names what was restored, because the reader
     * knows which draft was discarded.
     */
    protected function discardFlash(): string
    {
        return 'The draft was discarded and the live version restored.';
    }

    /**
     * Add whatever was typed in the discussion box. Posted as a plain field rather than a form, so an empty box is
     * ignored.
     */
    protected function handleCommentPost(
        Request $request,
        RevisionInterface $revision,
        User|CompanyUser $actor,
    ): void {
        $this->denyAccessUnlessGranted(
            RevisionVoter::COMMENT,
            $revision,
        );

        $message = trim(strval($request->request->get('message', '')));
        if ('' === $message) {
            return;
        }

        $this->revisionReviewService->comment(
            $revision,
            $actor,
            $message,
        );
    }
}
