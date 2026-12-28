<?php

declare(strict_types=1);

namespace App\State\Api;

final readonly class ApiVersion
{
    public const string CURRENT = 'v5.0.0';

    /** What a consumer puts on the wire: the `v` above is internal to the semantic-version parser. */
    public const string CURRENT_WIRE = '5.0.0';

    public const string SINCE = 'gewis_since_version';

    public const string UNTIL = 'gewis_until_version';

    public const string OPENAPI_VERSION_CONTEXT = 'api_contract_version';

    public const string RESOLVED_REQUEST_ATTRIBUTE = '_gewis_api_contract_version';
}
