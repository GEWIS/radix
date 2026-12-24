<?php

namespace App\SCIM;

use ArieTimmerman\Laravel\SCIMServer\Attribute\Collection;
use ArieTimmerman\Laravel\SCIMServer\Attribute\Complex;
use ArieTimmerman\Laravel\SCIMServer\Attribute\Constant;
use ArieTimmerman\Laravel\SCIMServer\Attribute\Eloquent;
use ArieTimmerman\Laravel\SCIMServer\Attribute\IdBasedMutableCollection;
use ArieTimmerman\Laravel\SCIMServer\Attribute\JSONCollection;
use ArieTimmerman\Laravel\SCIMServer\Attribute\Meta;
use ArieTimmerman\Laravel\SCIMServer\Attribute\Schema as AttributeSchema;
use ArieTimmerman\Laravel\SCIMServer\Exceptions\SCIMException;
use ArieTimmerman\Laravel\SCIMServer\Helper;
use ArieTimmerman\Laravel\SCIMServer\SCIM\Schema;
use ArieTimmerman\Laravel\SCIMServer\SCIMConfig as BaseSCIMConfig;
use App\Models\Group;
use Illuminate\Database\Eloquent\Builder;

/**
 * The subset of SCIM the radix sync uses, in the flat shape Authentik serves: externalId is
 * stored, returned and filterable on users and groups, names and emails round-trip, duplicate
 * names return 409, and member values are strings.
 */
class CustomSCIMConfig extends BaseSCIMConfig
{
    public function getGroupClass()
    {
        return Group::class;
    }

    public function getUserConfig()
    {
        return [
            'class' => Helper::getAuthUserClass(),
            'singular' => 'User',
            'withRelations' => [],
            'description' => 'User Account',
            'map' => (new Complex())->withSubAttributes(
                new class ('schemas', [
                    Schema::SCHEMA_USER,
                ]) extends Constant {
                    public function replace($value, &$object, $path = null)
                    {
                        $this->dirty = true;
                    }
                },
                new class ('id', null) extends Constant {
                    protected function doRead(&$object, $attributes = [])
                    {
                        return (string) $object->id;
                    }

                    public function remove($value, &$object, $path = null)
                    {
                        // read-only
                    }
                },
                new Meta('Users'),
                (new AttributeSchema(Schema::SCHEMA_USER, true))->withSubAttributes(
                    (new UniqueEloquent('userName', 'name'))->ensure('required'),
                    (new Eloquent('externalId', 'external_id'))->ensure('nullable'),
                    (new Eloquent('active'))->ensure('boolean')->default(false),
                    (new Complex('name'))->withSubAttributes(
                        (new Eloquent('formatted'))->ensure('nullable'),
                        (new Eloquent('givenName', 'given_name'))->ensure('nullable'),
                        (new Eloquent('familyName', 'family_name'))->ensure('nullable'),
                    ),
                    (new JSONCollection('emails'))->withSubAttributes(
                        (new Eloquent('value'))->ensure('required'),
                        (new Eloquent('type'))->ensure('nullable'),
                        (new Eloquent('primary'))->ensure('boolean')->default(false),
                    )->ensure('nullable', 'array'),
                    (new Collection('groups'))->withSubAttributes(
                        new StringEloquent('value', 'id'),
                        new class ('$ref') extends Eloquent {
                            protected function doRead(&$object, $attributes = [])
                            {
                                return route(
                                    'scim.resource',
                                    [
                                        'resourceType' => 'Groups',
                                        'resourceObject' => $object->id ?? 'not-saved',
                                    ],
                                );
                            }

                            public function applyComparison(Builder &$query, $path, $parentAttribute = null)
                            {
                                throw (new SCIMException('Filtering by the computed "$ref" attribute is not supported'))
                                    ->setCode(400)
                                    ->setScimType('invalidFilter');
                            }
                        },
                        new Eloquent('display', 'displayName'),
                    )->ensure('nullable', 'array'),
                ),
            ),
        ];
    }

    public function getGroupConfig()
    {
        return [
            'class' => $this->getGroupClass(),
            'singular' => 'Group',
            'withRelations' => ['members'],
            'description' => 'Group',
            'map' => (new Complex())->withSubAttributes(
                new class ('schemas', [
                    Schema::SCHEMA_GROUP,
                ]) extends Constant {
                    public function replace($value, &$object, $path = null)
                    {
                        $this->dirty = true;
                    }
                },
                new class ('id', null) extends Constant {
                    protected function doRead(&$object, $attributes = [])
                    {
                        return (string) $object->id;
                    }

                    public function remove($value, &$object, $path = null)
                    {
                        // read-only
                    }
                },
                new Meta('Groups'),
                (new AttributeSchema(Schema::SCHEMA_GROUP, true))->withSubAttributes(
                    (new UniqueEloquent('displayName'))->ensure('required'),
                    (new Eloquent('externalId', 'external_id'))->ensure('nullable'),
                    (new IdBasedMutableCollection('members'))
                        ->setDescription('A list of members of the Group.')
                        ->withSubAttributes(
                            (new StringEloquent('value', 'id'))->ensure('required'),
                            new class ('$ref') extends Eloquent {
                                protected function doRead(&$object, $attributes = [])
                                {
                                    return route(
                                        'scim.resource',
                                        [
                                            'resourceType' => 'Users',
                                            'resourceObject' => $object->id ?? 'not-saved',
                                        ],
                                    );
                                }

                                public function applyComparison(Builder &$query, $path, $parentAttribute = null)
                                {
                                    throw (new SCIMException('Filtering by the computed "$ref" attribute is not supported'))
                                        ->setCode(400)
                                        ->setScimType('invalidFilter');
                                }
                            },
                            new Eloquent('display', 'name'),
                        )->ensure('nullable', 'array'),
                ),
            ),
        ];
    }
}
