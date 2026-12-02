# Capabilities

One PHP file per ability. Its top-level webhook actions are listed in the
fixed table `WebMaven_Capabilities::HANDLERS`
(`includes/class-webmaven-capabilities.php`), one line each:

```php
'site_health_flags' => ['WebMaven_Cap_Diagnostics', 'site_health_flags'],
```

A handler receives `($parameters, $step_id)` and returns an array. Report a
failure by returning `['success' => false, 'error' => '...']` (never cached by
the replay cache) or by throwing. Handlers run only after the webhook JWT
check, and cannot replace an action that the dispatcher's switch already
handles. No filter or method adds to the table: the signed route runs this
plugin's own code only. Files load in name order from `includes/bootstrap.php`.
