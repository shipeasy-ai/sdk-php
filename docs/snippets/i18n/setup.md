Emit the i18n head tags — the profile's strings inlined for first paint plus
the loader `<script>` (public client key) — into your `<head>`, both for the same
`{{PROFILE}}` profile. Assumes `Shipeasy\configure()` ran at startup — see
Installation.

```php
use function Shipeasy\bootstrapScriptTag;
use function Shipeasy\devtoolsScriptTag;
use function Shipeasy\i18nHeadTags;

// Package-level helpers — backed by the SDK that configure() set up. EVERY
// argument is optional: the PUBLIC client key, profile and CDN origin come from
// configure(['clientKey' => ..., 'profile' => '{{PROFILE}}', 'projectId' => ...]).
$head = bootstrapScriptTag(
            ['user_id' => 'u_123'],       // optional: the request's user/attribute map
            ['anonId' => $anonId],        // optional opts: anonId, i18nProfile, baseUrl
        )
      . i18nHeadTags(
            null,                         // optional: this request's profile (null ⇒ configured)
            [],                           // optional opts: clientKey, baseUrl, hideUntilReady
        );

// Devtools overlay (Shift+Alt+S or ?se=1) — opens only for a signed-in
// Shipeasy session, so gating it on staff/env is optional.
// optional: ($projectId, ['clientKey' => ..., 'baseUrl' => ..., 'defer' => true])
$head .= devtoolsScriptTag();
```
