#!/usr/bin/env bash

# echo script commands to stdout
#set -x

# exit if any command fails
set -e

# The database requires TLS. run-tests.sh has already decoded the CA cert; decode it here
# when this script is run directly (e.g. `make test-integration`).
if [[ -z "$DB_CA_FILE_PATH" && -n "$SSL_CA_BASE64" ]]; then
    export DB_CA_FILE_PATH="/data/db_ca.pem"
    echo "$SSL_CA_BASE64" | base64 -d > "$DB_CA_FILE_PATH"
fi
echo "Wrote cert to $DB_CA_FILE_PATH"

cd /data

behat --no-interaction
