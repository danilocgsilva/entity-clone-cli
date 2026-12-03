# Entity Clone CLI

The interface to manipulate data of Entity Clone package: https://github.com/danilocgsilva/entity-clone

## Get a database entry

Use `app:get-entry` to retrieve a row by its ID and display its fields in a terminal table:

```sh
php bin/console app:get-entry --connection-id=1 --database-name=app --table-name=users --entry-id=42
```

Omit any of the connection, database, table, or entry ID options to enter that value interactively.

## Check an entity's foreign-key integrity

Use `app:check-entity-integrity` to inspect one record, show each foreign-key field and its current value, and check whether that value exists in the referenced table and column:

```sh
php bin/console app:check-entity-integrity --connection-id=1 --database-name=app --table-name=orders --record-id=42
```

Omit any option to provide its value interactively.

## Compare table fields

Use `anatomy:compare-fields` to compare field names and metadata for a common table across two database connections:

```sh
php bin/console anatomy:compare-fields --connection-id-1=1 --connection-id-2=2 --database-name=app --table-name=users
```

Omit the database or table option to select from the databases or tables common to both connections.

## Clone a database record

Use `app:clone-record` to clone a record. Pass `--disable-foreign-keys` to temporarily disable foreign-key checks on the target connection during the insert. If the option is omitted, the command asks whether to disable them:

```sh
php bin/console app:clone-record --source-connection-id=1 --target-connection-id=2 --source-database-name=app --table-name=users --record-id=42 --disable-foreign-keys
```

## Tests and environment

The environment already awaits to have the properly environment variables to connect to database. The tests is designed to work with real database. So provide the following variables to the environment:
* APP_ENV: you want to set at as 'dev' for development. Empty value already set it to 'dev'. For test, set it as 'test', considering the `phunit.xml`
* DB_NAME: might the named as 'entity_clone', or whatever you want
* DB_NAME_TEST: might the named as 'entity_clone_cli', or whatever you want
* DB_HOST: the host of your database
* DB_USER: the user of your database
* DB_PASSWORD: the password for your user database
