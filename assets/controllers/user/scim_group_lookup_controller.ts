import { LookupController } from '../decision/lookup.ts';

interface GroupMatch {
    sourceKey: string;
    displayName: string;
}

/* stimulusFetch: 'lazy' */
export default class extends LookupController<GroupMatch> {
    static targets = ['sourceKey'];

    declare readonly sourceKeyTarget: HTMLInputElement;

    protected label(match: GroupMatch): string {
        return match.displayName;
    }

    protected choose(match: GroupMatch): void {
        this.sourceKeyTarget.value = match.sourceKey;
    }
}
