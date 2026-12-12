Render translated copy on the server with `Shipeasy\t()`, and format values in
the profile's locale with `Shipeasy\i18nFormat()`. Assumes `Shipeasy\configure()`
ran at startup — see Installation.

```php
use function Shipeasy\i18nFormat;
use function Shipeasy\t;

// t($key, $variables = [], $profile = null)
//   $key       — the i18n key; returned verbatim when missing (never throws)
//   $variables — fills {{var}} placeholders; a numeric 'count' picks the
//                plural key (key.one / key.few / key.many / key.other)
//   $profile   — optional: this request's profile, default '{{PROFILE}}'
echo t('checkout.cta');
echo t('cart.items', ['count' => $count]);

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
