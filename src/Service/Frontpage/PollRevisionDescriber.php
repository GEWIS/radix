<?php

declare(strict_types=1);

namespace App\Service\Frontpage;

use App\Entity\Application\RevisionInterface;
use App\Entity\Frontpage\FrontpageLocalisedText;
use App\Entity\Frontpage\PollRevision;
use App\Service\Application\AbstractRevisionDescriber;
use App\ViewModel\Application\Review\RevisionSection;
use Override;
use Symfony\Component\Translation\TranslatableMessage;

use function assert;
use function count;
use function max;
use function Symfony\Component\Translation\t;

/**
 * Options have no identity across revisions, so a question asked again after being rejected is compared answer by
 * answer in written order; a removed answer appears as an emptied one.
 */
final class PollRevisionDescriber extends AbstractRevisionDescriber
{
    #[Override]
    protected function revisionClass(): string
    {
        return PollRevision::class;
    }

    /**
     * @inheritDoc
     */
    #[Override]
    protected function sections(
        RevisionInterface $revision,
        ?RevisionInterface $previous,
        bool $comparable,
    ): array {
        assert($revision instanceof PollRevision);
        assert(null === $previous || $previous instanceof PollRevision);

        $options = $revision->getOptions()->getValues();
        $previousOptions = $previous?->getOptions()->getValues() ?? [];

        $answers = [];
        $count = max(
            count($options),
            count($previousOptions),
        );

        for ($index = 0; $index < $count; ++$index) {
            $answers[] = $this->localisedField(
                new TranslatableMessage(
                    'Answer %number%',
                    ['%number%' => $index + 1],
                ),
                ($previousOptions[$index] ?? null)?->text,
                ($options[$index] ?? null)->text ?? new FrontpageLocalisedText(),
                $comparable,
            );
        }

        return [
            new RevisionSection(
                'question',
                t('Question'),
                [
                    $this->localisedField(
                        t('Question'),
                        $previous?->question,
                        $revision->question,
                        $comparable,
                    ),
                ],
            ),
            new RevisionSection(
                'answers',
                t('Answers'),
                $answers,
            ),
        ];
    }
}
