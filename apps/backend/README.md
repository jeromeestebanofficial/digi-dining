# DigiDining API

The Laravel API handles tenant and branch access, ordering, inventory, reporting, and platform administration. Start with the [repository guide](../../README.md) for local setup, configuration, and deployment.

Routes are defined in `routes/api.php`. Request handling lives in `app/Http`, with business operations in `app/Services`, Eloquent models in `app/Models`, and asynchronous work in `app/Jobs`. Database migrations and seeders are in `database/`.

Run `composer test` from this directory for the Pest suite. The test configuration uses an in-memory SQLite database.
