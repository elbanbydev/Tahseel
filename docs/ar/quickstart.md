# البداية السريعة (بالعربي)

دليل قصير يوصّلك من الصفر لأول دفعة. التفاصيل الكاملة في [README](README.md).

> **النسخة تجريبية (EXPERIMENTAL).** اللي اتجرب على خدمة حقيقية عند مزوّد هو **Kashier** (صفحة الدفع والاسترداد) و**Paymob** (إنشاء الجلسة وتوقيع الـ redirect) بس. Geidea وفوري متجربين على بيانات مسجلة، ودرايفر manual متجرب بمجموعة الاختبارات. ماتستلمش فلوس حقيقية لحد ما تجرب بنفسك.

## 1. التثبيت

```bash
composer require elbanbydev/tahseel
php artisan vendor:publish --tag=tahseel-config
```

مفيش مفاتيح افتراضية ولا حسابات تجريبية جوه الباكدج.

## 2. الإعداد

في `.env`، حط بيانات البوابة اللي عندك حساب عليها. مثال Paymob:

```env
TAHSEEL_GATEWAY=paymob
PAYMOB_SECRET_KEY=sk_test_...
PAYMOB_PUBLIC_KEY=pk_test_...
PAYMOB_HMAC_SECRET=...
PAYMOB_INTEGRATION_IDS=5123456
PAYMOB_NOTIFICATION_URL=https://your-app.test/tahseel/webhooks/paymob
PAYMOB_REDIRECTION_URL=https://your-app.test/checkout/done
```

كل بوابة ليها قسم في `config/tahseel.php` بالقيم المطلوبة بالظبط. قبل أول دفعة شغّل:

```bash
php artisan tahseel:check
```

بيطبع سطر لكل درايفر: `ok`، أو `missing` مع المفتاح الناقص واسم متغير البيئة.

## 3. أول دفعة

```php
use Tahseel\Data\Customer;
use Tahseel\Data\Money;
use Tahseel\Data\PaymentRequest;
use Tahseel\Facades\Tahseel;

$session = Tahseel::createPayment(new PaymentRequest(
    reference: 'ORDER-1042',
    amount: Money::of('250.00', 'EGP'),   // بيتخزن 25000 قرش
    customer: new Customer(
        firstName: 'Ahmed',
        lastName: 'Ali',
        phone: '+201000000000',
    ),
    idempotencyKey: 'order-1042-attempt-1',
));

return redirect()->away($session->checkoutUrl);
```

- المبلغ `Money` بيتخزن أعداد صحيحة بالقروش: 250.00 جنيه = 25000.
- `PaymentSession` فيها `orderId` و`checkoutUrl`. خزّن الـ reference والـ order id مع الأوردر، ده اللي بيرجع في الـ callback.
- لو أعدت بنفس `idempotencyKey`، هترجع نفس الجلسة والبوابة مش هتتكلم تاني.

عايز تتأكد إن المفاتيح شغالة فعلاً؟ `php artisan tahseel:smoke` بيعمل دفعة حقيقية واحدة على البوابة (بتحجز صفحة دفع بس، مفيش فلوس بتتحرك في الخطوة دي).

## 4. الـ callbacks

الباكدج بيسجّل `POST /tahseel/webhooks/{gateway}` لوحده (المسار بيتغير من `tahseel.webhooks.path`). وجّه `notification_url` بتاع البوابة عليه.

**مفيش callback بيتقرأ قبل ما التوقيع يطابق.** توقيع غلط = رفض، من غير تخمين. والتكرار بيتفلتر: نفس العملية بتتبعت لكودك مرة واحدة. ولو callback أقدم من واحد اتعالج وصل، مش هيرجّع الأوردر لحالة أقدم.

بتسمع النتيجة عن طريق الأحداث:

```php
use Illuminate\Support\Facades\Event;
use Tahseel\Events\PaymentSucceeded;

Event::listen(function (PaymentSucceeded $event) {
    $event->event->reference;        // 'ORDER-1042'
    $event->event->amount->minor;    // 25000
    $event->event->transactionId;    // رقم العملية عند البوابة
});
```

- `Tahseel\Events\PaymentSucceeded` — الدفع نجح.
- `Tahseel\Events\PaymentFailed` — الدفع فشل أو اترفض.

`redirection_url` اللي العميل بيرجع عليها **مش موقّعة** وأي حد يقدر يفتحها: ماتحدّثش حالة الأوردر منها أبدًا، الحالة بتتغير من الـ webhook المتحقق منه بس.

## 5. فودافون كاش وإنستاباي (درايفر manual)

مفيش محفظة مصرية بتنشر API تجار معلن، فالدرايفر ده بيعمل الجزء اليدوي صح:

1. `Tahseel::createPayment($request->withMethod('vodafone_cash'), 'manual')` بيرجع **مرجع** محدش يقدر يخمّنه وحساب التحويل (رقم المحفظة أو عنوان إنستاباي) والمبلغ، تعرضهم للعميل.
2. العميل بيحوّل المبلغ بالظبط وبيرفع صورة الإيصال على راوت الإثبات.
3. حد من فريقك بيراجع من **اللوحة** (`/tahseel/manual/panel`) ويوافق أو يرفض. الموافقة بتطلق نفس `PaymentSucceeded` بتاع البوابات.

الدرايفر ده محتاج migration:

```bash
php artisan vendor:publish --tag=tahseel-migrations
php artisan migrate
```

واللوحة **مقفولة افتراضيًا**: الراوتات بتتسجل بس لو حددت `panel.ability` في الإعداد، وكل طلب لازم يعدي الـ Gate ability ده:

```php
Gate::define('manage-payments', fn ($user) => $user->is_admin);
```

محدش يقدر يغيّر المبلغ من الفورم، والإيصالات على disk خاص مبتتعرضش من URL عام.

## 6. لو حاجة مش واضحة

- الشرح الكامل لكل درايفر وكل إعداد: [README](README.md).
- نتائج التجربة على sandboxes البوابات بالظبط: [sandboxes.md](sandboxes.md).
- مراجعة الأمان والتهديدات اللي اتجربت: [threat-model.md](threat-model.md) و[security-audit.md](security-audit.md).
