# الاختبار على الساندبوكس الحقيقي

الـ mock اللي في `mock/gateway.php` بيثبت إن الدرايفرات متوافقة مع بعضها. اللي بيثبت إنها متوافقة مع البوابة نفسها هو ساندبوكس البوابة بس. الصفحة دي بتسجّل اللي كل بوابة بتنشره عن حسابات الاختبار، متأكد منه من دوكيومنتيشن البوابة نفسها في نوفمبر 2026، واللي لسه مش متأكد منه.

## هل تقدر تجيب حساب اختبار، وبكام

| البوابة | حساب الاختبار | التكلفة | هوست الاختبار | محتاج إيه الأول |
| --- | --- | --- | --- | --- |
| Paymob | تسجيل مجاني من [eg.dashboard.paymob.com](https://eg.dashboard.paymob.com/). الاختبار واللايف توجل في نفس الداشبورد، والمفاتيح والـ integration IDs لكل مود لوحده | مجاني | نفس هوست اللايف `https://accept.paymob.com`. المود جوه المفتاح: `sk_test_` / `pk_test_` | حساب و integration ID للاختبار |
| Kashier | تسجيل ذاتي. أي حساب جديد بيبدأ **Test**، وكاشير بتقول إنك تقدر تجرب كل حاجة قبل الـ onboarding والتفعيل | مجاني | `https://test-api.kashier.io` و`https://test-fep.kashier.io` | تسجيل وخلاص |
| فوري | مفيش تسجيل API ذاتي. فوري ناشرة merchant code للـ staging في Postman collection بتاعتها، بس مش ناشرة الـ secure key | محتاج حساب تاجر | `https://atfawry.fawrystaging.com` | حساب تاجر عند فوري أو حد يجيبلك منه بيانات staging |
| Geidea | الدوكيومنتيشن بتقول "create a test account"، وصفحة test cards بتقول اسأل الـ Geidea contact يجيبلك test merchant public key. الكلامين على موقعهم | تسجيل مجاني معروض | مفيش هوست اختبار منفصل موثّق؛ هوست مصر `https://api.merchant.geidea.net`، يعني المفتاح هو اللي بيحدد المود | test merchant public key و API password |

الخلاصة العملية: **Kashier هي الوحيدة اللي مبرمج يقدر يجربها من الأول للآخر دلوقتي بإيميل بس.** Paymob بعدها، بشرط إن التسجيل المجاني يديك تست مود قبل التفعيل (شوف الأسئلة المفتوحة تحت). فوري وGeidea الاتنين بيعدّوك على حد.

## توجيه تحصيل على الساندبوكس

```dotenv
# Paymob: نفس الهوست، مفاتيح تست
PAYMOB_BASE_URL=https://accept.paymob.com
PAYMOB_SECRET_KEY=sk_test_...
PAYMOB_PUBLIC_KEY=pk_test_...
PAYMOB_HMAC_SECRET=...

# Kashier: هوستات التست
KASHIER_BASE_URL=https://test-api.kashier.io
KASHIER_OPERATION_BASE_URL=https://test-fep.kashier.io
KASHIER_SECRET_KEY=ksk_test_...
KASHIER_PAYMENT_API_KEY=...
KASHIER_MERCHANT_ID=MID-...

# فوري: هوست الـ staging
FAWRY_BASE_URL=https://atfawry.fawrystaging.com
FAWRY_MERCHANT_CODE=...
FAWRY_SECURE_KEY=...

# Geidea: نفس الهوست، مفتاح تاجر تست
GEIDEA_BASE_URL=https://api.merchant.geidea.net
GEIDEA_PUBLIC_KEY=...
GEIDEA_API_PASSWORD=...
```

راوت الـ webhook هو هو في كل مود. الساندبوكس محتاج URL عام للـ callback، وأي tunnel على الأبلكيشن اللي عندك بيقضي الغرض.

## بيانات الاختبار اللي كل بوابة بتنشرها

### Paymob

| النوع | القيمة |
| --- | --- |
| Mastercard | `5123456789012346`، انتهاء `01/39`، CVV `123` |
| Mastercard | `5123450000000008`، انتهاء `01/39`، CVV `123` |
| Visa | `4111111111111111`، انتهاء `01/39`، CVV `123` |
| محفظة | `01010101010`، MPIN `123456`، OTP `123456` |

### Kashier

كروت: `5111111111111118`، `5123456789012346`، `5123450000000008` (متسجل 3-D Secure)، `4012000033330026`، `4508750015741019` (متسجل 3-D Secure).

الـ CVV وتاريخ الانتهاء هما اللي بيحددوا النتيجة في التست مود. تاريخ الانتهاء بيتطابق حرفيًا، مش بيتقرا كتاريخ:

| الانتهاء | النتيجة |
| --- | --- |
| `06/25` | `APPROVED` |
| `05/25` | `DECLINED` |
| `04/27` | `EXPIRED_CARD` |
| `08/28` | `TIMED_OUT` |
| `01/37` | `ACQUIRER_SYSTEM_ERROR` |
| `02/37` | `UNSPECIFIED_FAILURE` |
| `05/37` | `UNKNOWN` |

الـ CVV: `100` مطابق، `101` مش بيتعالج، `102` مش مطابق. المحافظ: `01010101010` لفودافون كاش، و`01001001001` لأي محفظة تانية.

### فوري

الـ staging بيقبل الكروت دي بس:

| الكارت | الرقم | CVV | الانتهاء | النتيجة |
| --- | --- | --- | --- | --- |
| Visa | `4508 7500 1574 1019` | `100` | `01/39` | نجاح |
| Mastercard | `5123 4500 0000 0008` | `100` | `01/39` | نجاح |
| Yellow Card | `5078 0867 0005 3445` | `100` | `01/39` | نجاح، OTP `123456` |
| Yellow Card | `5078 0967 0005 3444` | `100` | `01/39` | مرفوض من المزوّد، OTP `123456` |

### Geidea

كروت: `5123450000000008` و`5555555555554444` (3-D Secure challenge)، `5123456789012346` (frictionless)، `4440000009900010` و`4440000042200014` (Visa)، `5588480000000003` (Mada)، `340000099900051` (Amex). الانتهاء `01/39` أو `01/35` بينجح، `05/39` مرفوض، `04/27` كارت منتهي، `08/28` timeout من المزوّد، `02/37` فشل غير محدد، `05/37` خطأ غير معروف. الـ CVV `100` مطابق، `101` مش بيتعالج، `102` مش مطابق.

## الصفحة دي مش بتثبت إيه

- مفيش حاجة هنا اتجربت على ساندبوكس حقيقي. مفيش حساب وراها، والقيم دي اللي كل بوابة بتنشرها، منقولة مع المصادر تحت.
- مفيش سيرفر حقيقي لأي بوابة شاف الدرايفرات دي بترد عليه. التوقيعات وترتيب الحقول وأشكال الـ endpoints في الباكدج دي جاية من الدوكيومنتيشن ومن API explorers عامة. التشغيل على ساندبوكس هو الحاجة الوحيدة اللي بتحوّل ده لإثبات.
- تسجيل Paymob المجاني متجربش. هل الحساب الجديد يقدر يستخدم تست مود قبل أي توثيق للبيزنس سؤال مفتوح، ودوكيومنتيشن Paymob مش بترد عليه في مكان واحد.
- Geidea في الـ overview بتقول "create a test account"، وفي صفحة test cards بتقول اسأل الـ contact يجيبلك public key. أنهي واحدة بتنطبق على تسجيل ذاتي جديد مش واضح.
- الـ merchant code بتاع staging عند فوري موجود في Postman collection العامة بتاعتهم، بس الـ secure key المطابق مش موجود، فالـ collection دي مش قابلة للتشغيل من حد برّه زي ما هي.

## المصادر

- بيانات Paymob: <https://developers.paymob.com/paymob-docs/need-help/setup-guides/getting-integration-credentials>
- بيانات اختبار Paymob: <https://developers.paymob.com/paymob-docs/need-help/setup-guides/test-credentials>
- مفاتيح ومودات Kashier: <https://developers.kashier.io/docs/get-started/api-keys>
- كروت اختبار Kashier: <https://developers.kashier.io/docs/get-started/testing>
- Kashier للانتقال للايف: <https://developers.kashier.io/docs/get-started/going-live>
- كروت staging عند فوري: <https://developer.fawrystaging.com/docs/testing/testing/testing>
- Postman collection بتاع فوري: <https://documenter.getpostman.com/view/18669092/2s935uG13d>
- Geidea overview: <https://docs.geidea.net/docs/overview>
- Geidea pre-requisites: <https://docs.geidea.net/docs/pre-requisites>
- كروت اختبار Geidea: <https://docs.geidea.net/docs/test-cards>
- endpoints Geidea لكل بلد: <https://docs.geidea.net/docs/express-checkout-wallets>

## تم التحقق على وضع التجربة الحقيقي لـ Kashier (2026-11-30)

اتجرّب بحساب Kashier مجاني في Test Mode على `https://test-api.kashier.io` و`https://test-fep.kashier.io`. مفيش فلوس حقيقية ولا تفعيل للتاجر.

| الخطوة | النتيجة |
| --- | --- |
| `tahseel:check` و`tahseel:smoke --gateway=kashier` | اتعملت session وفتحت صفحة الدفع بعلامة وضع التجربة |
| دفع ببيانات التجربة بتاعة الصفحة نفسها ومحاكي 3-D Secure | الدفع نجح ورجع بـ `paymentStatus=SUCCESS` |
| التحقق من توقيع الـ redirect بـ `KashierSignature::verifyRedirect()` | نجح بعد إصلاح: التوقيع الحقيقي على القيم الخام (النجوم في `maskedCard` مش بتتشفّر) |
| استرداد كامل بـ `refund()` | `REFUNDED` والنتيجة `SUCCESS` |

التجربة الحقيقية كشفت حاجتين واتصلحوا: sandbox بتاع Kashier بيرفض session من غير `merchantRedirect`، فالـ driver بقى يرفض بدري برسالة واضحة وأمر smoke بيبعت رابط رجوع مؤقت. والتانية وصفة توقيع الـ redirect فوق.

ما اتجربش: الـ webhook (محتاج رابط عام يتنده)، والـ void والـ capture.

## تم التحقق على وضع التجربة الحقيقي لـ Paymob (2026-11-30)

حساب Paymob المجاني (رقم موبايل + كود SMS، من غير مستندات) بيدّيك وضع التجربة ومفاتيح اختبار وintegration للكروت على طول.

| الخطوة | النتيجة |
| --- | --- |
| إنشاء intention بمفاتيح الاختبار الحقيقية (`tahseel:smoke --gateway=paymob`) | شغّال. رجع order حقيقي ورابط صفحة دفع. |
| الدفع على صفحة الدفع بكروت الاختبار المنشورة (محاكي 3-D Secure، اختيار `Y`) | **اترفض** في الكروت التلاتة برسالة "Merchant acquirer relationship does not support this Merchant Transaction Frequency". ده حد على حساب التجربة الجديد مش غلط في تحصيل. ماوصلناش لدفع ناجح. |
| التحقق من `hmac` في الـ redirect بمفتاح HMAC الحقيقي | **مطابق** لوصفة HMAC-SHA512 على الـ 20 حقل. |
| وصول الـ webhook، الاسترداد، الإلغاء، الـ capture | **ماتجربتش على الحقيقي.** مفيش عملية ناجحة ولا رابط callback عام. |

اتصلّح: الـ redirect اللي Paymob بيرجّع بيه العميل query مسطّح (`order` هو رقم الأوردر، والحقول المتداخلة بتيجي `source_data.pan` أو `source_data_pan` بعد ما PHP يقرأها). تحصيل كان بيتحقق من جسم الـ webhook بس. دلوقتي `PaymobSignature::verifyRedirect()` بتتحقق من الـ redirect، ومعاها اختبار انحدار.

## Geidea وفوري: مش ممكن تجربتهم من غير إنسان (2026-11-30)

- **Geidea:** لينك "Sign Up" في صفحة دخول البورتال بيشاور على host اختبار مش موجود. صفحة التسجيل الحقيقية (Geidea Pay، Payment Gateway) بتتحقق من الموبايل بـ SMS وبعدين بتطلب **رقم البطاقة القومية** قبل إنشاء الحساب. ده KYC تاجر على البورتال الحقيقي، فمفيش حساب اتعمل. سواق Geidea متحقق منه على fixtures مسجلة بس.
- **فوري:** مفيش تسجيل ذاتي للحصول على merchant code والـ secure key بتوع الـ staging. سواق فوري متحقق منه على fixtures مسجلة بس.
