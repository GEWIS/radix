<?php

declare(strict_types=1);

namespace App\State\Api;

final readonly class ApiVersion
{
    public const string INITIAL = 'v5.0.0';

    public const string INITIAL_WIRE = '5.0.0';

    public const string V5_10_0 = 'v5.10.0';

    public const string CURRENT = self::V5_10_0;

    /** What a consumer puts on the wire: the `v` above is internal to the semantic-version parser. */
    public const string CURRENT_WIRE = '5.10.0';

    public const string SERIALIZER_VERSION_CONTEXT = 'gewis_api_contract_version';

    public const string SINCE = 'gewis_since_version';

    public const string UNTIL = 'gewis_until_version';

    public const string PARAMETERS = 'gewis_parameter_versions';

    public const string OPENAPI_VERSION_CONTEXT = 'api_contract_version';

    public const string RESOLVED_REQUEST_ATTRIBUTE = '_gewis_api_contract_version';
}
