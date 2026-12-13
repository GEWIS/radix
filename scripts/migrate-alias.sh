#!/bin/sh

# This script allows selecting an alias
# If you put this directly in the makefile, replace $ with $$
set -e

read -rp "Enter EM_ALIAS (register or application): " alias
([ "$alias" = "register" ] || [ "$alias" = "application" ]) || (echo "Not a valid alias, expected register or application, exiting..."; exit 1)

# Each set names its own connection, so the configuration is the only thing that distinguishes the two.
if [ "$alias" = "application" ]; then
    configuration="--configuration=config/packages/migrations/application.yaml"
else
    configuration="--configuration=config/packages/migrations/register.yaml"
fi

export alias=$alias
export configuration=$configuration
