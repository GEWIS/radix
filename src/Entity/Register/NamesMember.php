<?php

declare(strict_types=1);

namespace App\Entity\Register;

/**
 * A sub-decision that names a member of its own.
 *
 * The distinction this draws is the one the `lidnr` column draws: a discharge or a withdrawal is also about a member,
 * but it identifies them through the installation or the granting it undoes, and it is that decision that names them.
 * Only the ones marked here keep a member on the record, which is what decides whether a decision may be removed once
 * that member has been deleted.
 */
interface NamesMember
{
    /**
     * The member this sub-decision names. Null only where the register never knew who it was, which are the
     * budgets and financial statements from before BV 1209.
     */
    public function getMember(): ?Member;
}
