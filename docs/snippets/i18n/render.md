Render translated copy on the server with `Shipeasy\t()`, and format values in
the profile's locale with `Shipeasy\i18nFormat()`. Assumes `Shipeasy\configure()`
ran at startup — see Installation.

```php
use function Shipeasy\i18nFormat;
use function Shipeasy\t;

// t($key, $fallback = null, $variables = [], $profile = null)
//   $key       — the i18n key (never throws)
//   $fallback  — optional copy for a missing key, rendered like a translation;
//                without it a missing key renders the key. An array here is
//                taken as $variables.
//   $variables — fills the message: {{var}} / {var}, {n, number}, {d, date},
//                {n, plural, …}, {n, selectordinal, …}, {g, select, …}; a
//                numeric 'count' also picks the plural key (key.one / key.few /
//                key.many / key.other)
//   $profile   — optional: this request's profile, default '{{PROFILE}}'
echo t('checkout.cta', 'Buy now');
echo t('cart.items', ['count' => $count]);
echo t('greeting', 'Hi {{name}}', ['name' => $name], profile: '{{PROFILE}}');
echo t('reply', '{gender, select, female {She} male {He} other {They}} replied', ['gender' => $gender]);
echo t('due', 'Due {d, date, long}', ['d' => $task->dueAt]); // DateTimeInterface | epoch ms | ISO string

// i18nFormat($profile = null) — formatters bound to the profile's locale
$f = i18nFormat();
echo $f->date($order->createdAt);       // DateTimeInterface | unix seconds | date string
echo $f->currency($order->total, 'EUR'); // amount + ISO 4217 code
echo $f->relative($comment->createdAt);  // "3 days ago" / "yesterday"
```

Client-rendered markup uses the browser SDK's `t()` once the head tags (see
setup) are in place:

```js
// browser, @shipeasy/sdk/client
import { t } from "@shipeasy/sdk/client";
element.textContent = t("checkout.cta");   // resolves from the {{PROFILE}} profile
```
