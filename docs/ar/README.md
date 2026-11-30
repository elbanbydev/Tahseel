# تحصيل (Tahseel)

باكدج Laravel صغير وواضح لبوابات الدفع المصرية. الإصدار 0.1 فيه درايفر واحد: **Paymob**، مبني على Intention API وتحويل Unified Checkout.

> **الحالة: 0.1.0، بداية.** دفع الكارت والمحفظة على Paymob شغال من الأول للآخر. الاسترداد والإلغاء والكابتشر والكروت المحفوظة وباقي البوابات (فوري، PayTabs، ميزة...) **مش موجودة** لسه. اقرأ قسم [اللي مش موجود](#اللي-مش-موجود-في-01) قبل ما تعتمد عليه.

## الفكرة

- **طلب واحد، وجلسة واحدة.** المبالغ أعداد صحيحة بالقروش، مش أرقام عشرية.
- **التحقق من التوقيع إجباري.** مفيش callback بيتقرأ قبل ما الـ HMAC يطابق، والمقارنة بتحصل في وقت ثابت.
- **التكرار بيتفلتر.** نفس العملية بتتحسب مرة واحدة.
- **Idempotency جوه الباكدج.** لو أعدت الطلب بنفس المفتاح هترجع نفس الجلسة بدل ما تتحسب مرتين.
- **اختبارات على تسجيلات حقيقية.** الدرايفر متختبر على رد Intention مسجّل و callback مسجّل، من غير أي اتصال بالشبكة.

## المتطلبات

- PHP 8.2 أو أحدث
- Laravel 10 أو 11 أو 12

## التركيب

الباكدج مش على Packagist لسه. ضيف المستودع الأول:

```json
{
    "repositories": [
        { "type": "vcs", "url": "https://github.com/elbanbydev/Tahseel" }
    ]
}
```

```bash
composer require elbanbydev/tahseel:dev-main
php artisan vendor:publish --tag=tahseel-config
```

## الإعداد

```dotenv
TAHSEEL_GATEWAY=paymob
PAYMOB_BASE_URL=https://accept.paymob.com
PAYMOB_CHECKOUT_URL=https://eg.checkout.paymob.com/
PAYMOB_SECRET_KEY=sk_test_...
PAYMOB_PUBLIC_KEY=pk_test_...
PAYMOB_HMAC_SECRET=...
PAYMOB_INTEGRATION_IDS=5123456
PAYMOB_NOTIFICATION_URL=https://your-app.test/tahseel/webhooks/paymob
PAYMOB_REDIRECTION_URL=https://your-app.test/checkout/done
```

| المفتاح | وظيفته |
| --- | --- |
| `secret_key` | من لوحة Paymob، Settings ثم API Keys. بيتبعت من السيرفر في هيدر `Authorization: Token sk_...`. |
| `public_key` | آمن للمتصفح، وبيستخدم في بناء رابط الدفع. |
| `hmac_secret` | بيوقّع كل callback. من غيره الباكدج بيرفض يقرأ أي webhook. |
| `integration_ids` | رقم لكل وسيلة دفع مفعّلة، مفصولين بفاصلة. أرقام الـ Test لازم تكون مع مفتاح Test. |
| `base_url` | `accept.paymob.com` لمصر، و`uae.paymob.com` و`ksa.paymob.com` و`oman.paymob.com`. |
| `checkout_url` | هوست Unified Checkout حسب المنطقة، لمصر `https://eg.checkout.paymob.com/`. |

المفتاح السري ومفتاح الـ HMAC مكانهم السيرفر بس. المفتاح العام هو الوحيد اللي يجوز يظهر في الفرونت.

## بدء عملية دفع

```php
use Tahseel\Data\Customer;
use Tahseel\Data\LineItem;
use Tahseel\Data\Money;
use Tahseel\Data\PaymentRequest;
use Tahseel\Facades\Tahseel;

$session = Tahseel::createPayment(new PaymentRequest(
    reference: 'ORDER-1042',                    // بيرجع في merchant_order_id
    amount: Money::of('250.00', 'EGP'),         // بيتخزن 25000 قرش
    customer: new Customer(
        firstName: 'أحمد',
        lastName: 'البنبي',
        phone: '+201070645696',
        email: 'ahmed@example.com',
        city: 'الزقازيق',
    ),
    items: [new LineItem('خطة Pro', Money::of('250.00'))],
    extras: ['customer_id' => '42'],
    idempotencyKey: 'order-1042-attempt-1',
));

return redirect()->away($session->checkoutUrl);
```

الـ `PaymentSession` فيه `intentionId` و`orderId` و`clientSecret` و`checkoutUrl` ورد البوابة الأصلي في `raw`. خزّن الـ reference ورقم الأوردر، دول اللي الـ callback بيرجعهم.

لو أعدت الطلب بنفس `idempotencyKey` هترجع نفس الجلسة من غير ما Paymob تتنادى تاني. المفاتيح بتتحفظ لمدة `tahseel.idempotency.ttl` (يوم واحد افتراضيًا).

## استقبال الـ callback

الباكدج بيسجّل `POST /tahseel/webhooks/{gateway}` (غيّره من `tahseel.webhooks.path`). حط `notification_url` في Paymob على `/tahseel/webhooks/paymob`.

الكontroler بيعمل الآتي:

1. يحسب HMAC-SHA512 على الـ 20 حقل الموقّعين، بالترتيب اللي Paymob موثّقاه، ويقارن في وقت ثابت.
2. يرجّع `401` لو التوقيع ناقص أو غلط، و`400` لو الـ payload مش `TRANSACTION`، و`200` مع `{"status":"duplicate"}` لو العملية اتعالجت قبل كده.
3. يطلق `WebhookReceived` وبعده حدث الدفع المناسب.

```php
use Illuminate\Support\Facades\Event;
use Tahseel\Events\PaymentSucceeded;

Event::listen(function (PaymentSucceeded $event) {
    $event->event->reference;       // 'ORDER-1042'
    $event->event->amount->minor;   // 25000
    $event->event->status;          // Tahseel\Enums\PaymentStatus
});
```

الأحداث: `WebhookReceived` و`PaymentSucceeded` و`PaymentPending` و`PaymentFailed` و`PaymentRefunded` و`PaymentVoided`.

### متعتمدش على الـ redirect

`redirection_url` مجرد راحة للمشتري في المتصفح، مش موقّعة، وأي حد يقدر يفتحها. حالة الأوردر بتتغير من الـ webhook الموقّع بس.

## اللي مش موجود في 0.1

- **مفيش استرداد ولا إلغاء ولا capture.** واجهات Paymob دي مش مغلّفة.
- **مفيش كروت محفوظة.** Card-token callback ليه قائمة حقول HMAC مختلفة ومش مدعوم.
- **callback نوع POST بس.** رد GET (Transaction Response) مش بيتقرأ.
- **درايفر واحد.** فوري وPayTabs وميزة لسه.
- **تعامل الـ null في الـ HMAC اجتهاد.** Paymob مش موضحة إزاي بتحوّل الـ `null` لنص. الباكدج بيعتبرها نص فاضي، وده سلوك PHP الافتراضي. لو callback فيه حقل null فشل في التحقق، سجّل الـ payload الخام وجرّبه على أداة HMAC بتاعتهم.
- **مفيش إعادة محاولة لإنشاء الـ intention.** فشل الشبكة بيرجع `GatewayException`؛ أعد المحاولة بنفس مفتاح الـ idempotency.

## بوابة جديدة

```php
Tahseel::extend('fawry', fn ($app) => new FawryGateway($app['config']['tahseel.drivers.fawry']));
```

أي درايفر بينفّذ `Tahseel\Contracts\Gateway`: `name()` و`createPayment()` و`verifyAndParseWebhook()`.

## الاختبارات

```bash
composer test        # Pest
composer analyse     # Larastan level 6 على src
composer format      # Pint
composer check       # التلاتة مع بعض
```

الاختبارات بتشتغل من غير إنترنت: الـ HTTP متزيّف والـ callbacks تسجيلات. اختبار الـ HMAC مثبّت النص المتجمّع والـ digest، فأي تغيير في ترتيب الحقول أو صياغة الـ boolean بيفشل فورًا.

## الترخيص

MIT. شوف [LICENSE.md](../../LICENSE.md).
