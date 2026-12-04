# Paykit

باكدج Laravel صغير وواضح لبوابات الدفع، في مصر والخليج وأي مكان. **جديد هنا؟ ابدأ من [البداية السريعة](quickstart.md).**
 فيه لحد دلوقتي سبعة وعشرين درايفر لبوابات: **Paymob** (Intention API مع Unified Checkout)، **Kashier** (Payment Sessions v3)، **فوري** (أرقام دفع من أي منفذ فوري)، **Geidea** (جلسات دفع على صفحتهم المستضافة)، **MyFatoorah** (روابط دفع الفواتير + webhook v2 موقّع)، **Tap** (صفحة دفع مستضافة + webhook بتوقيع `hashstring`)، **HyperPay** (ودجت COPYandPAY + webhook متشفّر AES-256-GCM)، **Checkout.com** (صفحة دفع مستضافة + webhook بتوقيع `Cko-Signature`)، **PayPal** (Orders v2 + تحقق `verify-webhook-signature`) و**Stripe** (Checkout Sessions + توقيع HMAC الموثّق في `Stripe-Signature`) و**Paystack** (صفحة دفع مستضافة لنيجيريا وغانا وجنوب أفريقيا وكينيا + نظامَي توقيع webhook موثّقين) و**Moyasar** (كروت سعودية ومدى وApple/Samsung Pay وSTC Pay على API واحد + webhooks بتوكن مشترك) و**Razorpay** (روابط دفع مستضافة للهند + HMAC-SHA-256 في كل حاجة) و**Mercado Pago** (صفحات Checkout Pro المستضافة لأمريكا اللاتينية + إشعارات موقّعة بالمانيفست) و**Mollie** (صفحة دفع مستضافة لأوروبا: iDEAL وBancontact وSEPA وKlarna وكروت وأكتر + webhooks مش موقّعة عمد، التحقق فيها بالجلب) و**Adyen** (جلسات Checkout مستضافة للشركات العالمية + webhooks قياسية موقّعة بـ HMAC) و**Flutterwave** (رابط دفع مستضاف في أفريقيا + webhooks بـ `verif-hash` بتتحقق تاني من الـ API) و**PayTabs** (صفحات دفع مستضافة في الخليج + webhooks بتوقيع على البودي الخام) **Klarna** (صفحات دفع مستضافة لأوروبا وأمريكا + callbacks بتوكن لمرة واحدة بتتحقق تاني من الـ API، مع خطوة تثبيت الأوردر الموثّقة) **Square** (روابط دفع مستضافة + إشعارات موقّعة على رابط الإشعار والبودي الخام) **Xendit** (جلسات دفع مستضافة في جنوب شرق آسيا + webhooks بتوكن `x-callback-token`) **Telr** (صفحات دفع مستضافة في الخليج + إشعارات موقّعة بـ SHA1) **Viva.com** (Smart Checkout في أوروبا + webhooks موقّعة بـ HMAC) و**PayU** (منصة PayU الأوروبية + إشعارات موقّعة بـ MD5) **Tabby** (تقسيط في الإمارات والسعودية + capture واسترداد وwebhooks متأمّنة بهيدر) و**Tamara** (تقسيط في السعودية والخليج + إشعارات متأمّنة بـ JWT مع خطوة authorise الموثّقة). ودرايفر الخمسة وعشرين، **manual**، بيغطي الحاجة اللي مفيش محفظة بتنشر API ليها: تحويل على رقم فودافون كاش أو عنوان إنستاباي، وحد من فريقك بيأكده من لوحة صغيرة. الدرايفرات الخليجية وPayPal وStripe وPaystack وMoyasar وRazorpay وMercado Pago وMollie وAdyen وFlutterwave وPayTabs وKlarna وSquare وXendit وTelr وViva.com وPayU وTabby وTamara متجربين على بيانات مسجلة بس لحد دلوقتي، لسه ماتشغلوش على حساب حقيقي.

> **الحالة: 0.4.0، تجريبية. ماتستلمش فلوس حقيقية بيها لسه.**
>
> اللي اتجرب على وضع التجربة الحقيقي عند مزوّد: **Kashier** (صفحة الدفع، توقيع الـ redirect، واسترداد) و**Paymob** (إنشاء جلسة دفع، وتوقيع HMAC على redirect حقيقي). ده كل حاجة. دفعة Paymob ناجحة، واسترداد/إلغاء/capture على Paymob، ووصول webhook حقيقي، **ماتجربوش** (حساب التجربة الجديد في Paymob رفض كل كروت الاختبار).
>
> **Geidea وفوري متجربين على بيانات مسجلة بس**: الكود ماشي على الوثائق المنشورة وبيانات متسجلة، ومااتشغلش على الخدمة الحقيقية، لأن الاتنين مبيدّوش حساب اختبار من غير إنسان عند المزوّد. درايفر manual (فودافون كاش وإنستاباي) متجرب بمجموعة الاختبارات بس. الكروت المحفوظة **مش موجودة** في أي درايفر.
>
> التفاصيل والنتايج بالظبط: [docs/ar/sandboxes.md](sandboxes.md). واقرأ كمان قسم [اللي مش موجود](#اللي-مش-موجود-في-01).

## البوابات المدعومة

| البوابة | بدء الدفع | التحقق من الـ webhook | استرداد / إلغاء | capture | ملاحظات |
| --- | --- | --- | --- | --- | --- |
| **Paymob** | `Paykit::gateway('paymob')` — Intention API وUnified Checkout | HMAC-SHA512 على الـ 20 حقل الموقّعين | استرداد وإلغاء | كروت الـ Auth بس | كارت ومحفظة وأي وسيلة تفعّلها كـ integration ID |
| **Kashier** | `Paykit::gateway('kashier')` — Payment Sessions v3 | HMAC-SHA256 في هيدر `x-kashier-signature` | استرداد وإلغاء | مش موثّق | صفحة دفع مستضافة، كارت ومحفظة |
| **فوري** | `Paykit::gateway('fawry')` — charge API ورقم دفع من أي منفذ | SHA-256 على `messageSignature` (Notification V2) | استرداد؛ والإلغاء بيلغي أوردر لسه مدفوعش | مش موثّق | أرقام دفع بس؛ الكارت والمحفظة مش مدعومين |
| **Geidea** | `Paykit::gateway('geidea')` — إنشاء جلسة وصفحة دفع مستضافة | HMAC-SHA256 على كائن الـ `order` الراجع | استرداد بس | مش موثّق | صفحة مستضافة؛ الوسائل اللي حسابك عند Geidea مفعّلها |
| **MyFatoorah** | `Paykit::gateway('myfatoorah')` — روابط فواتير SendPayment | HMAC-SHA256 (base64) في هيدر `myfatoorah-signature`، webhook v2 | طلب استرداد بيكمّله فريق MyFatoorah المالي | مش موثّق | الكويت والسعودية والخليج؛ متجرب على بيانات مسجلة بس لسه |
| **Tap** | `Paykit::gateway('tap')` — Charges API وصفحة مستضافة (`src_all`) | HMAC-SHA256 (hex) في هيدر `hashstring`، والمبلغ متنسّق على مقياس العملة | استرداد، والمبلغ مطلوب | مش موثّق | السعودية والكويت والإمارات والخليج؛ متجرب على بيانات مسجلة بس لسه |
| **HyperPay** | `Paykit::gateway('hyperpay')` — checkout سيرفر-لسيرفر وودجت الدفع | جسم متشفّر AES-256-GCM؛ وسم GCM هو التوقيع | استرداد، والمبلغ مطلوب | مش موثّق | السعودية والخليج؛ مدى والكروت؛ متجرب على بيانات مسجلة بس لسه |
| **Checkout.com** | `Paykit::gateway('checkoutcom')` — صفحة دفع مستضافة | HMAC-SHA256 (hex) على الجسم الخام في هيدر `Cko-Signature` | استرداد بيتقبّل آسنكرونياً (202) وبيكمّل مع webhook `payment_refunded` | مش موثّق | الشرق الأوسط والعالم؛ متجرب على بيانات مسجلة بس لسه |
| **PayPal** | `Paykit::gateway('paypal')` — Orders v2 وتحويل على رابط الموافقة | التحقق بيتم عبر endpoint باي بال نفسها `verify-webhook-signature` | استرداد كامل أو جزئي، بيتوجّه بـ capture id | خطوة تانية إجبارية بعد الموافقة، بالمبلغ كامل بس | دولي؛ مش بيدعم الجنيه المصري؛ متجرب على بيانات مسجلة بس لسه |
| **Stripe** | `Paykit::gateway('stripe')` — صفحة Checkout مستضافة | HMAC-SHA256 على `{t}.{الجسم الخام}` في هيدر `Stripe-Signature`، مقارنة ثابتة الزمن، وسماحية ٥ دقايق ضد الإعادة | استرداد كامل أو جزئي، بيتوجّه بـ payment intent id | مش مدعوم | دولي؛ مفيش حسابات تجار في مصر ولا معظم الخليج؛ متجرب على بيانات مسجلة بس لسه |
| **Paystack** | `Paykit::gateway('paystack')` — صفحة دفع مستضافة | نظامان موثّقان: `Paystack-Signature` (HMAC-SHA-512 على `{t}.{الجسم الخام}` بسر `whsec_` وسماحية ٣٠٠ ثانية ضد الإعادة) والقديم `x-paystack-signature` (HMAC-SHA-512 على الجسم الخام بمفتاح السر) | استرداد بيتحط في طابور آسنكرونياً، pending لحد webhook `refund.processed` | تحقق من السيرفر بعد الرجوع بـ `verifyTransactionStatus()` | نيجيريا وغانا وجنوب أفريقيا وكينيا؛ NGN/GHS/ZAR/KES/USD؛ متجرب على بيانات مسجلة بس لسه |
| **Moyasar** | `Paykit::gateway('moyasar')` — دفع بالـ API وتحويل على تحدي 3DS | مفيش توقيع: الـ webhook بيرد التوكن المشترك اللي سجلته، وبيتقارن بمقارنة ثابتة الزمن | استرداد سنكروناس، الرد نفسه بيقول `refunded` | تحقق من السيرفر بعد الرجوع بـ `fetchPaymentStatus()` | السعودية والخليج؛ الريال أولاً، مدى + كروت + STC Pay + سداد؛ متجرب على بيانات مسجلة بس لسه |
| **Razorpay** | `Paykit::gateway('razorpay')` — روابط دفع مستضافة | HMAC-SHA-256 على الجسم الخام في هيدر `X-Razorpay-Signature` (سر الـ webhook)، مقارنة ثابتة الزمن؛ ولرجوع المتصفح توقيع موثّق لوحده، `verifyCallbackSignature()` | استرداد pending لحد `refund.processed`؛ وبيتبعت هيدر `X-Refund-Idempotency` الموثّق | تحقق من السيرفر بعد الرجوع بـ `fetchPaymentStatus()` | الهند (+ ماليزيا/سنغافورة/أمريكا في الـ API)؛ الروبية أولاً؛ متجرب على بيانات مسجلة بس لسه |
| **Mercado Pago** | `Paykit::gateway('mercadopago')` — صفحات Checkout Pro مستضافة | HMAC-SHA-256 على المانيفست الموثّق `id:{data.id};request-id:{x-request-id};ts:{ts};` في هيدر `x-signature`، مقارنة ثابتة الزمن، سماحية ٣٠٠ ثانية؛ الإشعار مجرد إشارة، والدرايفر بيجيب الدفع للحقيقة | استرداد كامل (بودي فاضي) أو جزئي، المبلغ بالوحدة الكبرى العشرية؛ وبيتبعت هيدر `X-Idempotency-Key` الموثّق | تحقق من السيرفر بعد الرجوع بـ `fetchPaymentStatus()` | أمريكا اللاتينية (الأرجنتين/البرازيل/المكسيك/تشيلي/كولومبيا/بيرو/أوروجواي)؛ متجرب على بيانات مسجلة بس لسه |
| **Mollie** | `Paykit::gateway('mollie')` — صفحة دفع مستضافة | مش موقّع عمد: الـ webhook بيحمل بس رقم الدفع، والنموذج الأمني الموثّق هو الجلب الموثّق اللي بييجي بعده، فمكالمة مزيّفة مستحيل تعلّم أي حاجة إنها مدفوعة | استرداد كامل أو جزئي؛ كائن المبلغ مطلوب في كل استرداد | تحقق من السيرفر بعد الرجوع بـ `fetchPaymentStatus()` | أوروبا؛ اليورو أولاً، iDEAL وBancontact وSEPA وKlarna وكروت وأكتر؛ متجرب على بيانات مسجلة بس لسه |
| **Adyen** | `Paykit::gateway('adyen')` — جلسات Checkout مستضافة | HMAC-SHA-256 على الحمولة الموثّقة المتصلة بنقطتين، بمفتاح HMAC بعد فك ترميزه من hex، base64 في `additionalData.hmacSignature`؛ كل عنصر بيتأكد قبل ما أي عنصر يتقرأ | استرداد آسنكروني: بيتأكد الاستلام، وpending لحد webhook `REFUND`؛ المبلغ مطلوب | مفيش: Adyen بيحسم الحالة بالـ webhook | شركات عالمية؛ المبالغ بأصغر وحدة؛ متجرب على بيانات مسجلة بس لسه |
| **Flutterwave** | `Paykit::gateway('flutterwave')` — رابط دفع مستضاف (`POST /v3/payments`) | مفيش HMAC: الـ secret hash بتاع الداشبورد بيرجع زي ما هو في `verif-hash` وبيتقارن بزمن ثابت، وبعدين `GET /v3/transactions/{id}/verify` هو اللي بيحسم الحقيقة، فمكالمة مزيّفة مستحيل تعلّم حاجة إنها مدفوعة | استرداد كامل (من غير مبلغ) أو جزئي، بالوحدة الكبرى؛ `completed` يعني بدأ، و`completed-*` بس هي اللي خلصت | تحقق من السيرفر بعد الرجوع بـ `fetchPaymentStatus()` | نيجيريا وغانا وكينيا وجنوب أفريقيا وأكتر من أفريقيا؛ الوحدة الكبرى؛ متجرب على بيانات مسجلة بس لسه |
| **PayTabs** | `Paykit::gateway('paytabs')` — صفحة دفع مستضافة (`POST /payment/request`) | HMAC-SHA-256 بنظام hex على البودي الخام الكامل للـ callback بمفتاح الـ Server Key بتاع البروفايل، في هيدر `Signature`، مقارنة ثابتة الزمن؛ مجموعة الحالات الموثّقة مقفولة، فأي كود برّاها بيترفض مش بيتخمّن | استرداد بمبلغ مطلوب، برقم `tran_ref` الأصلي؛ و`P` يعني استرداد يدوي لسه pending | تحقق من السيرفر بـ `fetchPaymentStatus()` عن طريق `POST /payment/query` | السعودية والإمارات ومصر وعمان والأردن والكويت وقطر والمغرب والعراق؛ الوحدة الكبرى؛ متجرب على بيانات مسجلة بس لسه |
| **Klarna** | `Paykit::gateway('klarna')` — جلسة دفع + صفحة مستضافة (`POST /payments/v1/sessions` وبعدها `POST /hpp/v1/sessions`) | مفيش HMAC: التوكن الموثّق لمرة واحدة اللي في رابط `status_update` بيتقارن بزمن ثابت، وبعدها الجلسة بتتجاب تاني من الـ API، فمكالمة مزوّرة عمرها ما تعلّم حاجة مدفوعة | استرداد بمبلغ مطلوب، برقم الأوردر بتاع Klarna نفسه؛ مفيش استرداد كامل افتراضي | `placeOrder()` بعد ما العميل يفوّض: التفويض مش فلوس | أوروبا وأمريكا؛ تقسيط ودفع فوري؛ الوحدة الصغرى؛ متجرب على بيانات مسجلة بس لسه |
| **Square** | `Paykit::gateway('square')` — رابط دفع مستضاف عند Square (`POST /v2/online-checkout/payment-links`) | HMAC-SHA-256 بترميز base64 على رابط الإشعار وبعده البودي الخام، بمفتاح التوقيع بتاع الاشتراك، في هيدر `x-square-hmacsha256-signature`، مقارنة ثابتة الزمن؛ الإشعار إشارة، وقراءة الدفع الموثّقة هي الحقيقة | استرداد بمبلغ مطلوب، برقم الدفع بتاع Square؛ `PENDING` لحد ما Square توافق | تحقق من السيرفر بـ `fetchPaymentStatus()`؛ الدفعة `APPROVED` مفوّضة مش متحصّلة، فبترجع pending | أمريكا وكندا وبريطانيا وأيرلندا وأستراليا واليابان وفرنسا وإسبانيا؛ الوحدة الصغرى؛ متجرب على بيانات مسجلة بس لسه |
| **Xendit** | `Paykit::gateway('xendit')` — جلسة دفع بوضع `PAYMENT_LINK` (`POST /sessions`) | مفيش HMAC: توكن الـ callback من الداشبورد بيرجع زي ما هو في هيدر `x-callback-token`، بيتقارن بزمن ثابت، ومجموعة حالات الجلسة الموثّقة مقفولة، فأي حالة برّاها بتترفض مش بتتخمّن | استرداد بمبلغ مطلوب، برقم `payment_id` بتاع Xendit؛ `PENDING` لحد ما webhook الاسترداد يحسمها | مفيش: توكن الـ callback هو التوثيق الموثّق | إندونيسيا والفلبين وماليزيا وتايلاند وفييتنام وسنغافورة؛ المبالغ بأصغر وحدة؛ متجرب على بيانات مسجلة بس لسه |
| **Telr** | `Paykit::gateway('telr')` — صفحة دفع مستضافة (`POST /gateway/order.json` بالطريقة `create`) | SHA1 على المفتاح السري وبعده حقول العملية الموثّقة، متوصّلة بنقطتين، في `tran_check`، مقارنة ثابتة الزمن؛ والقيم المرمّزة بتتفك قبل الحساب، والحقل الغايب بيساهم بقيمة فاضية، زي ما الوثائق بتقول بالحرف | مش ملفوف: Telr موثّقة الاسترداد على منتج تاني، فالدرايفر مابيدّعيهوش | تحقق من السيرفر بـ `fetchPaymentStatus()` عن طريق الطريقة الموثّقة `check` | الإمارات والسعودية والخليج؛ المبالغ بالوحدة الكبرى كنص عشري؛ و`H` (مفوّض ومعلّق) بترجع pending مش مدفوعة؛ متجرب على بيانات مسجلة بس لسه |
| **Viva.com** | `Paykit::gateway('viva')` — أمر دفع Smart Checkout (`POST /checkout/v2/orders`) | HMAC-SHA-256 بنظام hex على البودي الخام في `Viva-Signature-256`، و`Viva-Signature` بـ SHA-1 كبديل موثّق، مقارنة ثابتة الزمن؛ ومعرّف الحدث وحالة العملية `StatusId` لازم يتفقوا وإلا الإشعار بيترفض | مش ملفوف: Viva موثّقة الاسترداد على منتج منفصل، فالدرايفر مابيدّعيهوش | مفيش: وثائق Viva بتقول أكّد بـ `OrderCode` و`TransactionId` و`StatusId` و`Amount`، وده اللي الدرايفر بيتحقق منه | أوروبا (Viva.com مُحصّل يوناني بانتشار أوروبي واسع)؛ الوحدة الصغرى؛ `F` منتهية، `A`/`C` معلّقة، `R` مستردة؛ متجرب على بيانات مسجلة بس لسه |
| **PayU** | `Paykit::gateway('payu')` — أمر PayU Global وتحويل (`POST /api/v2_1/orders`) | MD5 على البودي الخام متوصّل بالمفتاح التاني للـ POS، في `OpenPayu-Signature`، مقارنة ثابتة الزمن؛ وأي خوارزمية الدرايفر ماتأسّسش عليها بتترفض مش بتتخمّن | كامل (من غير مبلغ) أو جزئي، المبلغ بأصغر وحدة، برقم الأمر بتاع PayU؛ وأي حاجة PayU ماتقولهاش صريحة تفضل pending | مفيش: الإشعار الموقّع هو الحالة | أوروبا (PayU Global على secure.payu.com — مش PayU India)؛ المبالغ بأصغر وحدة كنصوص؛ `PENDING` و`WAITING_FOR_CONFIRMATION` معلّقة، وبس `COMPLETED` مدفوعة؛ متجرب على بيانات مسجلة بس لسه |
| **Tabby** | `Paykit::gateway('tabby')` — جلسة checkout مستضافة (`POST /api/v2/checkout`) | Tabby مابتوقّعش البودي: بتسجّل هيدر باسمك وقيمة من عندك، والدرايفر بيقارنها بزمن ثابت زي ما وثائق Tabby بتقول | كامل أو جزئي، المبلغ مطلوب (Tabby ماعندهاش استرداد كامل من غير مبلغ)، برقم الدفع بتاع Tabby | `POST /api/v2/payments/{id}/captures`؛ وبس الدفعة المتعمولها capture بتبقى `CLOSED` وبتتسوّى | الإمارات والسعودية (base URL حسب المنطقة: api.tabby.ai / api.tabby.sa)؛ المبالغ نصوص عشرية بـ AED أو SAR؛ `AUTHORIZED` معلّقة وبس `CLOSED` مدفوعة؛ متجرب على بيانات مسجلة بس لسه |
| **Tamara** | `Paykit::gateway('tamara')` — جلسة checkout مستضافة (`POST /checkout`) | JWT بـ HS256 متوقّع بمفتاح الإشعارات بتاعك، وبييجي في `Authorization: Bearer` وكمان في query parameter اسمه `tamaraToken`؛ الدرايفر بيتحقق من التوقيع بنفسه، ويتشيك على الانتهاء، ويرفض أي خوارزمية غير HS256 | كامل أو جزئي، المبلغ مطلوب، برقم `order_id` بتاع Tamara | مش متغلّف: capture عند Tamara نداء موثّق بيطلب أصناف الأمر معاه، فاللي الدرايفر بيعمله هو `authorise()` | السعودية والإمارات والبحرين والكويت وعُمان؛ المبالغ بوحدات رئيسية في `{amount, currency}`؛ `approved` معلّقة و`authorised` مدفوعة؛ `authorise()` هي الخطوة الموثّقة بعد إشعار الموافقة؛ متجرب على بيانات مسجلة بس لسه |
| **يدوي** (فودافون كاش، إنستاباي) | `Paykit::gateway('manual')` — مرجع، تحويل على محفظتك، وقرار من حد من فريقك | مفيش: التأكيد من اللوحة | مش منطبق | مش منطبق | مفيش API تجار تكلّمه؛ واللوحة مقفولة لحد ما تحدد Gate ability |
| **محافظ وتقسيط وميزة وإنستاباي** | عن طريق وسائل Paymob أو Kashier أو Geidea | - | - | - | مفيش API تجار معلن لأي منهم، شوف القسم تحت |

## جاي من Tahseel

Paykit كان اسمه Tahseel (`elbanbydev/tahseel`) لحد 0.4.x. الانتقال معناه package جديد في composer، والـ namespace `Paykit\`، وملف `config/paykit.php`، ومتغيرات `PAYKIT_*`، وأوامر `paykit:*`، ولينكات الـ webhook بقت `/paykit/webhooks/{gateway}` (اظبط `PAYKIT_WEBHOOKS_PATH=tahseel/webhooks/{gateway}` لو عايز تسيب اللينكات القديمة). جداول التحويل اليدوي بتتغير أسماؤها في مكانها بـ `php artisan migrate`. الخطوات كلها في إدخال 0.5.0 في [CHANGELOG](../../CHANGELOG.md).

## الفكرة

- **طلب واحد، وجلسة واحدة.** المبالغ أعداد صحيحة بالقروش، مش أرقام عشرية.
- **التحقق من التوقيع إجباري.** مفيش callback بيتقرأ قبل ما الـ HMAC يطابق، والمقارنة بتحصل في وقت ثابت.
- **التكرار بيتفلتر، والمتأخر كمان.** نفس العملية بتتحسب مرة واحدة، وأي callback أقدم من واحد اتعالج قبل كده لنفس الأوردر مش هيرجّع الأوردر لورا.
- **Idempotency جوه الباكدج.** لو أعدت الطلب بنفس المفتاح هترجع نفس الجلسة بدل ما تتحسب مرتين.
- **اختبارات على تسجيلات حقيقية.** الدرايفر متختبر على رد Intention مسجّل و callback مسجّل، من غير أي اتصال بالشبكة.

## المتطلبات

- PHP 8.2 أو أحدث
- Laravel 12، متختبر على PHP 8.2 و8.3 و8.4 في CI. الباكدج بيسمح بـ `illuminate/*` إصدار `^11.0 || ^12.0`، فهو بيتثبت على Laravel 11 كمان، بس تحديثات الأمان لـ Laravel 11 خلصت وCI مش بيغطيه.

## التركيب

الباكدج مش على Packagist لسه. ضيف المستودع الأول:

```json
{
    "repositories": [
        { "type": "vcs", "url": "https://github.com/elbanbydev/paykit" }
    ]
}
```

```bash
composer require elbanbydev/paykit:dev-main
php artisan vendor:publish --tag=paykit-config
```

## الإعداد

```dotenv
PAYKIT_GATEWAY=paymob
PAYMOB_BASE_URL=https://accept.paymob.com
PAYMOB_CHECKOUT_URL=https://eg.checkout.paymob.com/
PAYMOB_SECRET_KEY=sk_test_...
PAYMOB_PUBLIC_KEY=pk_test_...
PAYMOB_HMAC_SECRET=...
PAYMOB_INTEGRATION_IDS=5123456
PAYMOB_API_KEY=                      # اختياري، للاسترداد والإلغاء والكابتشر بس
PAYMOB_NOTIFICATION_URL=https://your-app.test/paykit/webhooks/paymob
PAYMOB_REDIRECTION_URL=https://your-app.test/checkout/done
```

| المفتاح | وظيفته |
| --- | --- |
| `secret_key` | من لوحة Paymob، Settings ثم API Keys. بيتبعت من السيرفر في هيدر `Authorization: Token sk_...`. |
| `public_key` | آمن للمتصفح، وبيستخدم في بناء رابط الدفع. |
| `hmac_secret` | بيوقّع كل callback. من غيره الباكدج بيرفض يقرأ أي webhook. |
| `integration_ids` | رقم لكل وسيلة دفع مفعّلة، مفصولين بفاصلة. أرقام الـ Test لازم تكون مع مفتاح Test. |
| `api_key` | اختياري. بيخلي الباكدج يجرّد `auth_token` قصير العمر اللي استرداد وإلغاء وكابتشر الـ acceptance بيقبلوه كمان في الـ body. |
| `base_url` | `accept.paymob.com` لمصر، و`uae.paymob.com` و`ksa.paymob.com` و`oman.paymob.com`. |
| `checkout_url` | هوست Unified Checkout حسب المنطقة، لمصر `https://eg.checkout.paymob.com/`. |

المفتاح السري ومفتاح الـ HMAC مكانهم السيرفر بس. المفتاح العام هو الوحيد اللي يجوز يظهر في الفرونت.

### اتأكد من الإعداد قبل أول دفعة

```bash
php artisan paykit:check
```

بيطبع صف لكل درايفر: `ok`، أو `missing` مع اسم المفتاح والمتغير اللي تظبطه، أو `not configured` للدرايفر اللي مليتهوش أصلاً. الدرايفر اللي مفيهوش ولا مفتاح مش بيفشّل الأمر؛ لكن البوابة الافتراضية لازم تكون كاملة. وبيقول كمان إذا كان راوت الـ webhook شغال وعلى أنهي مسار.

### تتأكد إن مفاتيحك شغالة

`paykit:check` بيقرأ الإعدادات بس، ومش ممكن يعرف إذا كانت المفاتيح صحيحة ولا لأ. الأمر ده بيعمل عملية دفع حقيقية واحدة من الدرايفر:

```bash
php artisan paykit:smoke
php artisan paykit:smoke --gateway=kashier --amount=1.00 --method=card
```

بيطبع الـ endpoint والـ reference ورقم الجلسة والأوردر ولينك الدفع (أو رقم مرجع فوري)، وبيقولك الـ callback المفروض ييجي على فين. ومفيش أي فلوس بتتحصّل: كل درايفر في الباكدج بيعمل في الخطوة دي مجرد صفحة دفع أو رقم مرجع. المبلغ الافتراضي 1.00 بعملة الدرايفر.

لو البوابة رفضت الطلب، الأمر بيرجع بكود فشل وبيطبع رسالة البوابة نفسها، وهي عادةً الرسالة المفيدة ("Invalid API key" أو "merchant not enabled for wallets"). ولو الـ endpoint مش باين إنه تيست، بيحذّرك الأول، لأن Paymob بيخدم حسابات التيست واللايف من نفس الهوست: المفاتيح هي اللي بتحدد، مش اللينك.

ادفع الجلسة دي بكارت تيست وراقب الـ callback وهو بيوصل على `/paykit/webhooks/{gateway}` عشان تتأكد إن الدورة كلها شغالة، بما فيها التحقق من التوقيع.

## بدء عملية دفع

```php
use Paykit\Data\Customer;
use Paykit\Data\LineItem;
use Paykit\Data\Money;
use Paykit\Data\PaymentRequest;
use Paykit\Facades\Paykit;

$session = Paykit::createPayment(new PaymentRequest(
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

لو أعدت الطلب بنفس `idempotencyKey` هترجع نفس الجلسة من غير ما Paymob تتنادى تاني. المفاتيح بتتحفظ لمدة `paykit.idempotency.ttl` (يوم واحد افتراضيًا).

### لما البوابة متجاوبش

التايم أوت أو قطع الاتصال مش دفعة فاشلة، دي دفعة مجهولة. الباكدج بيحوّلها لـ `GatewayException` ورسالتها بتقول كده:

```text
paymob create intention did not get an answer from the gateway (cURL error 28: ...).
The request may or may not have been processed: check the gateway dashboard before retrying.
```

إعادة المحاولة في إنشاء الدفع بنفس `idempotencyKey` آمنة: الجلسة المخزّنة بترجع والبوابة مش بتتنادى تاني. أما إعادة محاولة استرداد فمش آمنة، لأن المحاولة الأولى ممكن تكون حوّلت الفلوس فعلاً. والباكدج عمره ما بيعيد المحاولة لوحده.

## استقبال الـ callback

الباكدج بيسجّل `POST /paykit/webhooks/{gateway}` (غيّره من `paykit.webhooks.path`). حط `notification_url` في Paymob على `/paykit/webhooks/paymob`.

الكontroler بيعمل الآتي:

1. يحسب HMAC-SHA512 على الـ 20 حقل الموقّعين، بالترتيب اللي Paymob موثّقاه، ويقارن في وقت ثابت.
2. يرجّع `401` لو التوقيع ناقص أو غلط، و`400` لو الـ payload مش `TRANSACTION`، و`200` مع `{"status":"duplicate"}` لو العملية اتعالجت قبل كده، و`200` مع `{"status":"stale"}` لو الـ callback أقدم من واحد اتعالج قبل كده لنفس الأوردر.
3. يطلق `WebhookReceived` وبعده حدث الدفع المناسب.

```php
use Illuminate\Support\Facades\Event;
use Paykit\Events\PaymentSucceeded;

Event::listen(function (PaymentSucceeded $event) {
    $event->event->reference;       // 'ORDER-1042'
    $event->event->amount->minor;   // 25000
    $event->event->status;          // Paykit\Enums\PaymentStatus
});
```

الأحداث: `WebhookReceived` و`PaymentSucceeded` و`PaymentPending` و`PaymentFailed` و`PaymentRefunded` و`PaymentVoided`.

### التكرار والـ callbacks اللي بتيجي بترتيب مقلوب

البوابات بتعيد المحاولة. Paymob بيفضل يعيد الـ callback لحد ما ياخد `200`، وKashier وFawry نفس الحكاية، فالعملية الواحدة ممكن توصلك أكتر من مرة. الباكدج بيتعامل مع ده قبل ما يطلق أي حدث:

- **التكرار** — نفس العملية (أو نفس الـ payload لو الـ callback مفيهوش transaction id) بتتطلق مرة واحدة بس. الإعادة بتاخد `{"status":"duplicate"}`. المفاتيح بتتخزن لمدة `paykit.webhooks.dedupe_ttl` ثانية (يومين افتراضيًا).
- **الترتيب المقلوب** — أي callback وقته أقدم من واحد اتعالج قبل كده لنفس الأوردر بيترمى ويرجّع `{"status":"stale"}`. يعني `PENDING` قديم بيوصل بعد `SUCCEEDED` مش هيرجّع الأوردر لورا. والـ callback اللي مفيهوش وقت مقروء عمره ما بيتعامل كـ stale.

الاتنين محتاجين cache مشترك لو شغّال على أكتر من سيرفر. ظبّطهم على نفس الـ store:

```php
'webhooks' => [
    'deduplicate' => env('PAYKIT_WEBHOOKS_DEDUPLICATE', true),
    'ordering' => env('PAYKIT_WEBHOOKS_ORDERING', true),
    'store' => env('PAYKIT_WEBHOOKS_STORE'),   // null = الـ cache الافتراضي للتطبيق
    'dedupe_ttl' => (int) env('PAYKIT_WEBHOOKS_DEDUPE_TTL', 172800),
],
```

اقفل أي واحد فيهم لو الكود بتاعك بيظبط حالة الأوردر بنفسه. والرد بـ `200` على callback مترمي مقصود: أي رد مش 2xx بيخلي البوابة تعيد callback الباكدج هيرميه تاني.

### متعتمدش على الـ redirect

`redirection_url` مجرد راحة للمشتري في المتصفح، مش موقّعة، وأي حد يقدر يفتحها. حالة الأوردر بتتغير من الـ webhook الموقّع بس.

## الاسترداد والإلغاء

الاسترداد والإلغاء والكابتشر ليهم كونتراكتات لوحدهم، `SupportsRefunds` و`SupportsVoids` و`SupportsCapture`، فأي درايفر بيدّعي بس اللي بوابته موثّقة فعلاً.

```php
use Paykit\Data\Money;
use Paykit\Data\RefundRequest;
use Paykit\Data\VoidRequest;
use Paykit\Facades\Paykit;

// استرداد كامل لمعاملة Paymob. الـ id جاي من الـ callback.
$result = Paykit::refund(RefundRequest::forTransaction('555123456'), 'paymob');

// استرداد جزئي لأوردر Kashier.
$result = Paykit::refund(RefundRequest::forOrder($orderId, Money::of('100.00'), 'customer asked'), 'kashier');

// إلغاء دفعة قبل ما تتسوّى.
$result = Paykit::void(VoidRequest::forTransaction('555123456'), 'paymob');

$result->status;        // Paykit\Enums\PaymentStatus
$result->succeeded();
```

| البوابة | استرداد | إلغاء | بيتعنون إزاي |
| --- | --- | --- | --- |
| Paymob | كامل أو جزئي | أيوه | transaction id الرقمي |
| Kashier | كامل أو جزئي | أيوه، في نفس اليوم | Kashier order id، واختياري transaction معيّنة |
| فوري | كامل أو جزئي، المبلغ مطلوب | بيلغي أوردر **لسه مدفوعش** | رقم مرجع فوري |
| Geidea | كامل أو جزئي، المبلغ مطلوب | مش مدعوم | Geidea order id |
| MyFatoorah | كامل أو جزئي؛ طلب بتراجعه MyFatoorah، فالنتيجة pending لحد ما يجي webhook REFUND_STATUS_CHANGED | مش مدعوم | الـ PaymentId أو الـ InvoiceId |
| Tap | كامل أو جزئي، المبلغ مطلوب | مش مدعوم | الـ charge id بتاع Tap |
| HyperPay | كامل أو جزئي، المبلغ مطلوب | مش مدعوم | الـ payment id بتاع HyperPay |
| Checkout.com | كامل أو جزئي؛ بيتقبّل آسنكرونياً ويفضل pending لحد الـ webhook | مش مدعوم | الـ payment id بتاع Checkout.com |
| PayPal | كامل (بودي فاضي) أو جزئي، المبلغ نص عشري | مش مدعوم | الـ capture id بتاع باي بال، مش الـ order id |
| Stripe | كامل أو جزئي، المبلغ بأصغر وحدة | مش مدعوم | الـ payment intent id بتاع Stripe |
| Paystack | كامل أو جزئي، المبلغ بأصغر وحدة؛ بيتحط في طابور، pending لحد الـ webhook | مش مدعوم | الـ transaction reference |
| Moyasar | كامل أو جزئي، المبلغ بأصغر وحدة؛ سنكروناس | مش مدعوم | الـ payment id (UUID) بتاع Moyasar |
| Razorpay | كامل أو جزئي، المبلغ بأصغر وحدة؛ pending لحد webhook الاسترداد | مش مدعوم | الـ payment id (pay_...) بتاع Razorpay |
| Mercado Pago | كامل (بودي فاضي) أو جزئي، المبلغ بالوحدة الكبرى العشرية | مش مدعوم | رقم الدفع الرقمي |
| Mollie | كامل أو جزئي، المبلغ بالوحدة الكبرى كنص عشري بخانتين؛ المبلغ مطلوب في كل استرداد | مش مدعوم | الـ payment id (tr_...) بتاع Mollie |
| Adyen | كامل أو جزئي، المبلغ بأصغر وحدة ومطلوب؛ بيتأكد الاستلام، وpending لحد webhook REFUND | مش مدعوم | الـ pspReference بتاع الدفع |
| Flutterwave | كامل (من غير مبلغ) أو جزئي، المبلغ بالوحدة الكبرى؛ `completed` مستني الصرف و`completed-*` خلص | مش مدعوم | رقم العملية (`data.id`)؛ ورقم الاسترداد نفسه بيرجع للمتابعة |
| PayTabs | كامل أو جزئي، المبلغ بالوحدة الكبرى ومطلوب؛ على عملية sale أو capture متأكدة بس؛ `P` يعني استرداد يدوي لسه pending | مش مدعوم | الـ `tran_ref` الأصلي؛ و`tran_ref` بتاع الاسترداد بيرجع |
| Klarna | كامل أو جزئي، المبلغ بالوحدة الصغرى ومطلوب؛ فوري على أوردر متحصّل | مش مدعوم | رقم الأوردر بتاع Klarna من `placeOrder()`، مش مرجعك |
| Square | كامل أو جزئي، المبلغ بالوحدة الصغرى ومطلوب؛ `PENDING` لحد ما Square توافق | مش مدعوم | رقم الدفع بتاع Square |
| Xendit | كامل أو جزئي، المبلغ بأصغر وحدة ومطلوب؛ `PENDING` لحد ما webhook الاسترداد يحسمها | مش مدعوم | رقم `payment_id` بتاع Xendit اللي webhook الجلسة بيجيبه |
| PayU | كامل (من غير مبلغ، زي ما موثّق) أو جزئي، المبلغ بأصغر وحدة | مش مدعوم | رقم الأمر بتاع PayU |
| Tabby | كامل أو جزئي، المبلغ مطلوب | مش مدعوم | رقم الدفع بتاع Tabby |
| Tamara | كامل أو جزئي، المبلغ مطلوب | مش مدعوم | رقم الأمر بتاع Tamara |

التفاصيل اللي بتوجع:

- **الدرايفر اللي مش قادر بيقول كده.** `Paykit::refund()` و`Paykit::void()` بيرموا `UnsupportedOperationException` لو البوابة مش منفّذة الكونتراكت، بدل ما يبعتوا حاجة شكلها معقول.
- **فوري وGeidea محتاجين المبلغ حتى في الاسترداد الكامل.** مفيش عندهم API بمعنى "استرد الباقي"، فابعت `Money` مع الطلب.
- **إلغاء فوري هو Cancel Unpaid Order API.** بيشتغل بس والأوردر لسه مدفوعش، وتوقيعه بترتيب مختلف عن الاسترداد: `orderRefNo + merchantAccount + lang + secureKey`.
- **Kashier بيخدم عمليات الأوردر من هوست مختلف.** `https://fep.kashier.io` (`https://test-fep.kashier.io` في التيست)، مش هوست الـ payment sessions. غيّرها بـ `KASHIER_OPERATION_BASE_URL`.
- **استرداد وإلغاء وكابتشر Paymob على acceptance API.** الباكدج بيبعت الـ secret key في `Authorization: Token ...`، ولو `PAYMOB_API_KEY` متظبّط بيجرّد كمان `auth_token` قصير العمر اللي الإندبوينتس دي بتقبله في الـ body.

### الكابتشر (capture)

الكابتشر هو النص التاني في دورة auth/capture: الـ authorization بيحجز الفلوس على كارت العميل، والكابتشر هو اللي بينقلها لك. Paymob هو الدرايفر الوحيد اللي موثّق الخطوة دي، وللكارت بس.

```php
use Paykit\Data\CaptureRequest;
use Paykit\Data\Money;

// تحصيل المبلغ المصرّح به كله. الـ id هو transaction id بتاعة الـ auth.
$result = Paykit::capture(CaptureRequest::forTransaction('555123456'), 'paymob');

// أو تحصيل جزء منه.
$result = Paykit::capture(CaptureRequest::forTransaction('555123456', Money::of('100.00')), 'paymob');
```

حاجات Paymob مش هيسيبك تعملها:

- **الكابتشر للكارت وبس، ولمعاملة Auth.** Paymob موثّق الكابتشر لوسيلة الكارت بنوع معاملة Auth، يعني الدفعة لازم تكون اتعملت على integration متظبّط Auth، مش integration بيع عادي.
- **الكابتشر لازم يحصل قبل ما الـ authorization تنتهي.** الـ authorization حجز له مدة. لو عدّت، مفيش حاجة تتحصّل، والفلوس بترجع للعميل.
- **الكابتشر الجزئي ما يزيدش عن المبلغ المصرّح به.** حصّل الباقي والـ authorization لسه سارية، أو سيب الباقي يروح.
- **أي درايفر تاني بيرفض.** `Paykit::capture()` بيرمي `UnsupportedOperationException` على Kashier وفوري وGeidea، لأنهم مش موثّقين خطوة كابتشر.

## Kashier

```dotenv
KASHIER_BASE_URL=https://api.kashier.io          # للتجربة: https://test-api.kashier.io
KASHIER_SECRET_KEY=ksk_test_...
KASHIER_PAYMENT_API_KEY=pk_test_...
KASHIER_MERCHANT_ID=MID-1234-567
KASHIER_ALLOWED_METHODS=card,wallet
KASHIER_WEBHOOK_URL=https://your-app.test/paykit/webhooks/kashier
KASHIER_REDIRECT_URL=https://your-app.test/checkout/done
```

```php
$session = Paykit::gateway('kashier')->createPayment($request);

return redirect()->away($session->checkoutUrl);
```

تلات تفاصيل مهمة في Kashier:

- **المبالغ نصوص عشرية.** Kashier بياخد `"250.00"` مش قروش. الباكدج بيحوّل العدد الصحيح لنص عشري، فـ 19.99 جنيه تتبعت `"19.99"` ومش هتتحول لـ 19.989999.
- **التوقيع في هيدر.** كل webhook موقّع HMAC-SHA256 بمفتاح Payment API Key، على الحقول اللي Kashier نفسه بيذكرها في `signatureKeys`، مرتبة ومُرمّزة. الباكدج بيتحقق من `x-kashier-signature` قبل ما يقرأ أي حاجة.
- **الـ redirect موقّع كمان.** كل باراميتر في الـ query ما عدا `signature` و`mode`، بالترتيب اللي وصل بيه:

```php
use Paykit\Gateways\Kashier\KashierSignature;

$query = $request->query();
$isGenuine = KashierSignature::verifyRedirect($query, $query['signature'] ?? null, config('paykit.drivers.kashier.api_key'));
```

هيدر `api-key` في Kashier هو **Payment API Key**، و`Authorization` بياخد **Secret Key** زي ما هو من غير `Bearer`. الاتنين مش بدل بعض، ولكل مود (Test/Live) مفاتيحه.


## فوري

فوري مختلف: العميل مش بيتحوّل لأي صفحة. أنت بتعمل charge، فوري بترجع رقم دفع، والعميل بيدفعه من أي منفذ فوري.

```dotenv
FAWRY_BASE_URL=https://www.atfawry.com            # للتجربة: https://atfawry.fawrystaging.com
FAWRY_MERCHANT_CODE=1tSa6uxz2nTwlaAmt38enA==
FAWRY_SECURE_KEY=...
FAWRY_PAYMENT_METHOD=PayAtFawry
FAWRY_LANGUAGE=en-gb
FAWRY_NOTIFICATION_URL=https://your-app.test/paykit/webhooks/fawry
```

```php
$session = Paykit::gateway('fawry')->createPayment($request);

// اعرض دول للعميل. مفيش رابط دفع تحوّله عليه.
$session->paymentReference;   // "9001234567"
$session->expiresAt;          // تاريخ الانتهاء زي ما فوري رجعته
$session->checkoutUrl;        // null
```

تلات تفاصيل مهمة في فوري:

- **التوقيع SHA-256 عادي، مش HMAC.** الـ digest على `merchantCode + merchantRefNum + customerProfileId (فاضي لو مش موجود) + paymentMethod + المبلغ برقمين عشريين + secureKey`. المفتاح بيتلزق في آخر النص، مش بيتستخدم كمفتاح HMAC. لو استخدمت `hash_hmac` الناتج يختلف وفوري ترفض كل طلب.
- **الإشعارات موقّعة بنفس الطريقة** وبتيجي في `messageSignature`، على `fawryRefNumber + merchantRefNumber + paymentAmount + orderAmount + orderStatus + paymentMethod + paymentRefrenceNumber + secureKey`. المبلغين بيتحسبوا برقمين عشريين، ورقم الدفع بيكون فاضي في إشعار إنشاء الأوردر. الباكدج بيتحقق قبل ما يقرأ، وبيترجم `orderStatus`: `PAID` نجاح، `REFUNDED` و`PARTIAL_REFUNDED` استرداد، `CANCELED` و`EXPIRED` و`FAILED` فشل، `NEW` منتظر.
- **رابط الإشعار بيتسجل عند فوري، مش بيتبعت مع كل أوردر.** فريق فوري بيحطه وقت التفعيل؛ الباكدج بيبعته كمان في `orderWebHookUrl` لو حبيت تغيّره لكل أوردر.

**الكارت والمحفظة مش مدعومين، وده مقصود.** واجهة الكارت في فوري بتاخد رقم الكارت نفسه، وده مالوش لازمة في باكدج سيرفر، وتوقيع صفحة الدفع المستضافة مش منشور. ومحفظة MWALLET محتاجة OTP من العميل في النص. لو طلبت أي منهم الباكدج بيرمي `UnsupportedOperationException` بوضوح.

## Geidea

Geidea بتشتغل على خطوتين: تنشئ session، وبعدين تحوّل العميل لصفحة الدفع المستضافة بتاعتهم.

```dotenv
GEIDEA_BASE_URL=https://api.merchant.geidea.net          # السعودية: https://api.ksamerchant.geidea.net، الإمارات: https://api.geidea.ae
GEIDEA_PUBLIC_KEY=...
GEIDEA_API_PASSWORD=...
GEIDEA_CALLBACK_URL=https://your-app.test/paykit/webhooks/geidea
GEIDEA_RETURN_URL=https://your-app.test/checkout/done
GEIDEA_PHONE_COUNTRY_CODE=+20
```

```php
$session = Paykit::gateway('geidea')->createPayment($request);

return redirect()->away($session->checkoutUrl);
```

تلات تفاصيل مهمة في Geidea:

- **الـ public key هو اسم المستخدم في Basic auth.** كل طلب إنشاء جلسة بيتصادق بـ `base64(publicKey:apiPassword)` وبيتوقّع HMAC-SHA256 بمفتاح الـ API password على `publicKey + المبلغ برقمين عشريين + العملة + merchantReferenceId + التوقيت`. صيغة التوقيت `Y/m/d H:i:s`؛ حط `GEIDEA_TIMEZONE` لو منطقة التطبيق مش اللي عايز توقّعها.
- **الـ callback موقّع على كائن الـ `order`، مش على الـ payload كله.** الـ digest على `merchantPublicKey + amount + currency + orderId + status + merchantReferenceId + timeStamp` وبعدين Base64. الباكدج بيتحقق من `signature` قبل ما يقرأ أي حاجة. Geidea بتطلب من التجار ما يعتمدوش على الدفع غير لما الحالة `Success` وكودين الاستجابة `000`، فأي `Success` بكود تاني بيترجع فاشل.
- **`merchantReferenceId` هو رقم طلبك.** مرجع الـ API عند Geidea بيوصف الحقل كـ UUID، لكن مثال دليل الـ checkout عندهم بيبعت رقم تجاري عادي. الباكدج بيبعت رقمك زي ما هو عشان الـ callback يطابق طلبك؛ ولو حسابك رافض مرجع مش UUID، ابعت UUID كـ reference في `PaymentRequest`.

الوسائل اللي صفحة الدفع بتعرضها بتتحدد من إعدادات حسابك عند Geidea، عشان كده الدرايفر بيتجاهل `PaymentRequest::$method`.

## MyFatoorah

MyFatoorah بتغطي الكويت والسعودية وباقي الخليج. التدفق رابط فاتورة: بتنشئ فاتورة، MyFatoorah بترجعلك رابط دفع، والعميل بيدفع فيه.

```dotenv
MYFATOORAH_BASE_URL=https://api.myfatoorah.com          # للتجربة: https://apitest.myfatoorah.com
MYFATOORAH_API_KEY=...
MYFATOORAH_WEBHOOK_SECRET=...
MYFATOORAH_CALLBACK_URL=https://your-app.test/checkout/done
MYFATOORAH_WEBHOOK_URL=https://your-app.test/paykit/webhooks/myfatoorah
```

```php
$session = Paykit::gateway('myfatoorah')->createPayment($request);

return redirect()->away($session->checkoutUrl);
```

تلات تفاصيل مهمة في MyFatoorah:

- **المبالغ بالوحدة الكبيرة.** MyFatoorah بتاخد `250.00` دينار كويتي، مش فلس. الباكدج بيحوّل المبلغ الصحيح بتاعك لرقم عشري، فدفعة 19.99 ماتبقاش أبداً `19.989999`.
- **كل طلب POST بتوكن Bearer، والأخطاء بتتخبى جوا 200.** MyFatoorah بترجع HTTP 200 حتى في الفشل مع `IsSuccess: false` في الجسم؛ الباكدج بيفحص العلامة دي، مش كود الحالة بس.
- **توقيع الـ webhook على قائمة حقول موثّقة.** كل نوع event في v2 بيوقّع قائمة `Key=Value` مرتبة خاصة بيه بسر الـ webhook (HMAC-SHA-256 وبعدين base64) في هيدر `myfatoorah-signature`. الباكدج بيبني النص ده من الـ payload ويتحقق قبل القراءة، وبيرفض أي نوع event أو حالة معاملة مش معروفة بدل ما يخمّن.

الاسترداد عن طريق `Paykit::refund()` هو **طلب** فريق MyFatoorah المالي بينفذه، فالنتيجة بترجع pending والإتمام بييجي كـ webhook من نوع `REFUND_STATUS_CHANGED`.

## Tap

Tap بتغطي السعودية والكويت والإمارات وباقي الخليج. التدفق صفحة مستضافة: بتنشئ charge بمصدر `src_all`، Tap بترجعلك رابط صفحة فيها كل الوسائل اللي حسابك مفعّلها (KNET ومدى والكروت)، والعميل بيدفع فيها.

```dotenv
TAP_BASE_URL=https://api.tap.payments          # host واحد؛ المفتاح sk_test_... أو sk_live_... هو اللي بيحدد الوضع
TAP_SECRET_KEY=sk_test_...
TAP_REDIRECT_URL=https://your-app.test/checkout/done
TAP_WEBHOOK_URL=https://your-app.test/paykit/webhooks/tap
```

```php
$session = Paykit::gateway('tap')->createPayment($request);

return redirect()->away($session->checkoutUrl);
```

تلات تفاصيل مهمة في Tap:

- **سر واحد بيعمل كل حاجة.** هو توكن Bearer في كل طلب API، وهو كمان المفتاح اللي بيوقّع الـ webhooks في هيدر `hashstring`.
- **المبلغ الموقّع متنسّق على مقياس العملة.** وصفت الـ `hashstring` بتنسّق المبلغ على مقياس ISO 4217 بتاع العملة قبل الهاش: `2.00` للريال لكن `2.000` للدينار الكويتي والبحريني والعماني والأردني، والـ gateway reference الفاضي بيفضل ليبله موجود بقيمة فاضية. الباكدج بيبني النص ده بالظبط؛ ولوحد بيهاش المبلغ الخام من الـ JSON هيرفض كل webhook كويتي حقيقي.
- **الاسترداد محتاج المبلغ.** API الاسترداد بتاع Tap بياخد `charge_id` ومبلغ (مفيش عندهم نداء "استرد الباقي")، والسبب enum موثّق: أي سبب حر بيتحوّل لـ `requested_by_customer`.

## HyperPay

HyperPay هي المشغّل الأكبر في السعودية والخليج وورا مدى. التدفق بتاعها ودجت مش تحويل: نداء سيرفر-لسيرفر بيجهّز checkout، وصفحة الدفع عندك بتحمّل سكربت الودجت بتاع HyperPay برقم الـ checkout.

```dotenv
HYPERPAY_BASE_URL=https://eu-prod.oppwa.com          # للتجربة: https://eu-test.oppwa.com
HYPERPAY_ENTITY_ID=...
HYPERPAY_ACCESS_TOKEN=...
HYPERPAY_WEBHOOK_SECRET=...                          # 64 حرف hex، من الـ webhook اللي بتظبطه في لوحة التحكم
HYPERPAY_SHOPPER_RESULT_URL=https://your-app.test/checkout/done
```

```php
$session = Paykit::gateway('hyperpay')->createPayment($request);

// HyperPay بتتضمّن كودجت: الـ checkoutUrl في الجلسة هو سكربت الودجت،
// والـ intentionId هو رقم الـ checkout اللي فورم صفحتك بيستخدمه.
```

تلات تفاصيل مهمة في HyperPay:

- **الـ webhook متشفّر، والتشفير هو التوقيع.** كل رسالة متشفّرة AES-256-GCM بالسر الـ 64 حرف hex اللي بتظبطه على الـ webhook؛ الـ IV ووسم التحقق بييجوا في الهيدرز. أي جسم مزوّر أو متلاعب فيه بيفشل يتفك، فالتحقق هو `openssl_decrypt` أو لأ. ظبط الـ webhook في لوحة التحكم (Administration -> Webhooks)، جرّبه هناك وفعّله.
- **الحالة بتتعرف من result codes مش من كلمة status.** الباكدج بيترجم العائلات الموثّقة: `000.000.*` و`000.100.1**` و`000.3**` و`000.6**` وأكواد "راجّع يدوياً" `000.400.0**`/`000.400.100` نجاح؛ و`000.200.**` ومجموعتين المراجعة الآسنكرونية pending؛ وأي حاجة تانية بتفشل في الاتجاه الآمن.
- **الاسترداد نداء backoffice.** `POST /v1/payments/{id}` بـ `paymentType=RF` ومبلغ؛ مفيش طريق مختصر للاسترداد الكامل.

## Checkout.com

Checkout.com بتخدم الشرق الأوسط من مركز دبي على نفس الـ API العالمي. التدفق صفحة دفع مستضافة: بتنشئ hosted payment، Checkout.com بترجعلك رابط تحويل، والعميل بيدفع فيه.

```dotenv
CHECKOUTCOM_BASE_URL=https://api.checkout.com          # للتجربة: https://api.sandbox.checkout.com
CHECKOUTCOM_SECRET_KEY=sk_sbox_...
CHECKOUTCOM_WEBHOOK_SECRET=...                         # مفتاح التوقيع المتولّد على الـ webhook في لوحة التحكم
CHECKOUTCOM_SUCCESS_URL=https://your-app.test/checkout/done
```

```php
$session = Paykit::gateway('checkoutcom')->createPayment($request);

return redirect()->away($session->checkoutUrl);
```

تلات تفاصيل مهمة في Checkout.com:

- **المبالغ أرقام صحيحة بأصغر وحدة.** `25000` يعني 250.00 ريال. الباكدج بيبعت الرقم الصحيح مباشرة، فدفعة 19.99 ماتبقاش أبداً `19.989999`.
- **التوقيع على الجسم الخام بايت ببايت.** هيدر `Cko-Signature` هو HMAC-SHA-256 (hex) بمفتاح توقيع الـ webhook على البايتات اللي وصلت بالظبط؛ إعادة تسلسل الـ JSON قبل التحقق بتكسر كل توقيع. الباكدج بيتحقق من الجسم الخام الأول وبعدين يقرأه.
- **الاسترداد بيتقبّل، مش بيكمّل في الحال.** الـ API بيرد 202 برقم action؛ والإتمام بييجي كـ webhook من نوع `payment_refunded`، فـ `Paykit::refund()` بترجع pending. أنواع الأحداث اللي الدرايفر مش بيترجمها (المنازعات، تحقق الكروت) بترفض بصوت عالي، مبتتخمّنش.

## PayPal

باي بال هو أول درايفر دولي: Orders v2 من السيرفر مباشرة، من غير JavaScript SDK. بتنشئ order، بتحوّل العميل على رابط الموافقة بتاع باي بال، باي بال بترجّعه على الـ return URL بتاعك، وبعدها بتعمل capture.

```dotenv
PAYPAL_BASE_URL=https://api-m.paypal.com          # للتجربة: https://api-m.sandbox.paypal.com
PAYPAL_CLIENT_ID=...
PAYPAL_CLIENT_SECRET=...
PAYPAL_WEBHOOK_ID=...                             # الـ webhook اللي بتسجله في لوحة المطورين
PAYPAL_RETURN_URL=https://your-app.test/checkout/done
```

```php
$session = Paykit::gateway('paypal')->createPayment($request);

return redirect()->away($session->checkoutUrl);   // صفحة الموافقة بتاعة باي بال

// على الـ return URL، اعمل capture للـ order المعتمد (الـ `token` في الـ query هو الـ order id):
$result = Paykit::gateway('paypal')->capture(CaptureRequest::forTransaction($request->query('token')));
```

أربع تفاصيل مهمة في باي بال:

- **الـ capture خطوة تانية إجبارية.** الـ order المعتمد مابيحركش فلوس لحد ما تعمله capture؛ وعشان كده webhook `CHECKOUT.ORDER.APPROVED` بيفضل pending في الباكدج. وباي بال بتاخد المبلغ المعتمد كله، فالـ capture الجزئي بيترفض بدل ما ياخد أكتر من المطلوب من غير ما تحس.
- **باي بال هو اللي بيتحقق من الـ webhook.** مفيش وصفة HMAC محلية تغلط فيها: الهيدرز الخمسة `PAYPAL-TRANSMISSION-*` مع الحدث المستلم بيرجعوا لـ endpoint بتاع باي بال `verify-webhook-signature`، ومابيتقبلش غير `SUCCESS`. والـ webhook id من لوحة المطورين جزء من التحقق ده.
- **المبالغ نصوص عشرية مش أرقام صحيحة.** `"250.00"` دولار. الباكدج بيصيغ من أصغر وحدة، فـ 19.99 ماتوصلش أبداً `19.989999`.
- **مفيش جنيه مصري ولا عملات خليجية.** قايمة العملات المدعومة في باي بال 24 عملة (دولار، يورو، استرليني ونحوهم)؛ التاجر المصري أو الخليجي بيحصّل بعملة مدعومة وباي بال بتحوّل لرصيد حسابه. للتحصيل المحلي بالجنيه، الدرايفرات المصرية هي الحل.

الاسترداد بيتوجّه بـ capture id مش order id؛ والمبلغ الفاضي بيرجع اللي فاضل كله، والمبلغ المحدد بيبقى استرداد جزئي. متجرب على بيانات مسجلة بس، مفيش حساب باي بال حقيقي شغّال لسه.

## Stripe

Stripe بقى تاني درايفر دولي، على صفحات Checkout المستضافة: بتنشئ session، بتحوّل العميل على صفحة Stripe، والـ webhooks بتحسم الحالة.

```dotenv
STRIPE_SECRET_KEY=sk_live_...                        # sk_test_... للتجربة، نفس الـ host
STRIPE_WEBHOOK_SECRET=whsec_...                      # الـ endpoint اللي بتعمله في لوحة التحكم
STRIPE_SUCCESS_URL=https://your-app.test/checkout/done
```

```php
$session = Paykit::gateway('stripe')->createPayment($request);

return redirect()->away($session->checkoutUrl);
```

أربع تفاصيل مهمة في Stripe:

- **وصفة التوقيع منشورة، والباكدج ماشي عليها حرف بحرف.** هيدر `Stripe-Signature` فيه `t=` وتوقيع أو أكتر `v1=`؛ القيمة المتوقعة HMAC-SHA-256 على `{t}.{الجسم الخام}` بمفتاح الـ endpoint (`whsec_`)، بمقارنة ثابتة الزمن. أي scheme تاني بيترمي (v0 هو scheme التجربة الموثّق عندهم، فتجاهله هو حماية الـ downgrade الموثّقة)، والتوقيع الأقدم من خمس دقايق بيترفض كإعادة تشغيل.
- **الـ session المكتملة مش دايماً فلوس.** حدث `checkout.session.completed` بيشتغل لوسايل الدفع الآسنكرونية قبل ما الفلوس تتحرك؛ الباكدج بيقرا `payment_status` الموثّق ومايرجعش نجاح غير لو `paid`.
- **المبالغ بأصغر وحدة تاني.** `25000` يعني 250.00 دولار، بتتبعت رقم صحيح، نفس اتفاق الدرايفرات المصرية.
- **التوفر هو الحد الحقيقي.** حسابات التجار في Stripe مش متاحة في مصر ولا معظم الخليج (الإمارات هي الاستثناء على stripe.com/global). الدرايفر بيخدم جمهور الباكدج الدولي؛ والتاجر المصري ليه الدرايفرات المحلية.

الاسترداد بيتوجّه بـ payment intent id؛ والمبلغ الفاضي بيرجع اللي فاضل كله، والمبلغ المحدد استرداد جزئي بأصغر وحدة. متجرب على بيانات مسجلة بس، مفيش حساب Stripe حقيقي شغّال لسه.

## Paystack

Paystack هو تالت درايفر دولي وأول درايفر أفريقي متخصص في الباكدج: صفحة دفع مستضافة لنيجيريا وغانا وجنوب أفريقيا وكينيا (NGN وGHS وZAR وKES، وUSD لبعض الحسابات).

```dotenv
PAYSTACK_SECRET_KEY=sk_live_...                      # sk_test_... للتجربة، نفس الـ host
PAYSTACK_WEBHOOK_SECRET=whsec_...                    # من Developers -> API configuration
PAYSTACK_CALLBACK_URL=https://your-app.test/checkout/done
```

```php
$session = Paykit::gateway('paystack')->createPayment($request);

return redirect()->away($session->checkoutUrl);
```

أربع تفاصيل مهمة في Paystack:

- **الإيميل مطلب الـ API مش طلبنا.** `POST /transaction/initialize` محتاج إيميل العميل، فالدرايفر بيرفض الطلب من غيره بدل ما الـ API هو اللي يرفضه.
- **نظامَي توقيع موثّقين، والاتنين مدعومين.** الهيدر الحالي `Paystack-Signature` فيه `t=` وقيم `v1=`؛ القيمة المتوقعة HMAC-SHA-512 على `{t}.{الجسم الخام}` بسر التوقيع (`whsec_`) من لوحة التحكم، مع سماحية ٣٠٠ ثانية الموثّقة ضد الإعادة. والـ webhooks اللي لسه بتوصل بالهيدر القديم `x-paystack-signature` (HMAC-SHA-512 صافي على الجسم الخام بمفتاح السر) بتتحقق بمفتاح السر.
- **المرجع هو المقبض.** التحقق بعد الرجوع بيتم بـ `GET /transaction/verify/{reference}`، متاح بـ `verifyTransactionStatus()`، والاسترداد بيتوجّه بنفس المرجع.
- **الاسترداد طابور مش حكم.** `POST /refund` بيرد 200 والاسترداد pending؛ الفلوس بتتسوّى لما webhook `refund.processed` (أو `refund.failed`) يوصل، فالدرايفر بيرجع Pending والـ webhook هو اللي بيقلب الحالة.

المبالغ بأصغر وحدة برضه، `2500000` يعني 25,000.00 نايرا. متجرب على بيانات مسجلة بس، مفيش حساب Paystack حقيقي شغّال لسه.

## Moyasar

Moyasar هو رابع درايفر دولي والمتخصص السعودي: API واحد لمدى وفيزا/ماستركارد/أمكس وApple Pay وSamsung Pay وSTC Pay وفواتير سداد.

```dotenv
MOYASAR_SECRET_KEY=sk_live_...                       # sk_test_... للتجربة، نفس الـ host
MOYASAR_WEBHOOK_SECRET=التوكن-اللي-سجلته              # من Settings -> Webhooks، اختيارك إنت
MOYASAR_CALLBACK_URL=https://your-app.test/checkout/done
```

```php
$session = Paykit::gateway('moyasar')->createPayment($request);

return redirect()->away($session->checkoutUrl); // تحدي الـ 3DS
```

خمس تفاصيل مهمة في Moyasar:

- **مفيش صفحة مستضافة.** نموذج Moyasar هو فورم جوه صفحتك أو API مباشر، فالدفع بالكارت بيحتاج الكارت اللي العميل دخّله في `extras.card` (name, number, month, year, cvc)، ودي مسؤولية PCI بتاعة صفحتك مش الباكدج. ولما الدفع يرجع `initiated`، الحقل الموثّق `source.transaction_url` هو تحدي الـ 3DS، وده اللي بيبقى checkout url للجلسة.
- **STC Pay وسيلة دفع مش تحويل لصفحة.** بـ `method: 'stcpay'` و`extras.mobile` (05xxxxxxxx أو +9665... أو 009665...) بينتعمل الدفع والعميل بيكمّله برمز OTP على موبايله؛ مفيش checkout url. خطوة تأكيد الـ OTP (`POST /stc_pays/{id}/proceed`) موثّقة بس تفاعلية، فالباكدج بينشئ الدفع ويسيب خطوة الـ OTP لواجهتك دلوقتي.
- **إنت اللي بتسمي رقم الدفع.** الحقل الموثّق `given_id` (UUID بتولّده إنت) بيبقى هو رقم الدفع، ودي آلية الحماية من التكرار عندهم. ابعت رقمك في `extras.given_id` أو الدرايفر هيولّد واحد؛ ومرجعك التجاري بيركب دايماً في `metadata.reference` وبيرجعلك في كل رد وwebhook.
- **التحقق من الـ webhook توكن مشترك مش توقيع.** Moyasar بيرد التوكن اللي سجلته في حقل `secret_token` جوه كل payload؛ الدرايفر بيقارنه بمقارنة ثابتة الزمن. دي الطريقة الموثّقة، أضعف من HMAC، فخلّي الـ endpoint على HTTPS وخلّي التوكن طويل وعشوائي.
- **الاسترداد سنكروناس.** `POST /v1/payments/{id}/refund` بيقلب الحالة `refunded` في الرد نفسه؛ والمبلغ الفاضي بيرجع اللي اتقبض كله. و`fetchPaymentStatus()` هو فحص `GET /v1/payments/{id}` الموثّق بعد الرجوع.

متجرب على بيانات مسجلة بس، مفيش حساب Moyasar حقيقي شغّال لسه.

## Razorpay

Razorpay هو خامس درايفر دولي والمتخصص الهندي. المنتج الرئيسي عندهم (Standard Checkout) عبارة عن مودال JavaScript في المتصفح من غير رابط مستضاف، فالدرايفر مبني على المنتج المستضاف الموثّق بداله: روابط الدفع (Payment Links).

```dotenv
RAZORPAY_KEY_ID=rzp_live_...                          # rzp_test_... للتجربة، نفس الـ host
RAZORPAY_KEY_SECRET=...
RAZORPAY_WEBHOOK_SECRET=...                           # من Dashboard -> Webhooks، سر مستقل
RAZORPAY_CALLBACK_URL=https://your-app.test/checkout/done
```

```php
$session = Paykit::gateway('razorpay')->createPayment($request);

return redirect()->away($session->checkoutUrl); // رابط rzp.io القصير
```

خمس تفاصيل مهمة في Razorpay:

- **لمرجعك قواعد.** الحقل الموثّق `reference_id` لازم يبقى فريد لكل رابط وبحد أقصى 40 حرف؛ الدرايفر بيرفض الأطول من كده قبل الإرسال، والـ API بيرفض المكرر.
- **تلات توقيعات موثّقة، اتنين منفذين وواحد مش بتاعنا.** الـ webhooks بتحمل `X-Razorpay-Signature`، وهو HMAC-SHA-256 على الجسم الخام بسر الـ webhook (بيتحقق بمقارنة ثابتة الزمن قبل أي parsing). ورجوع المتصفح بيحمل `razorpay_signature`، وهو HMAC-SHA-256 على `payment_link_id|reference_id|status|payment_id` بسر الـ API، تحقق منه بـ `verifyCallbackSignature($query)` لما العميل يرجع. والوصفة التالتة (`order_id|payment_id` بتاعة Standard Checkout) خاصة بتدفق المودال اللي الدرايفر مش بيستخدمه.
- **الفلوس هي المقبوضة مش المصرّح بيها.** `payment.authorized` يعني الفلوس محجوزة؛ إشارات "سلّم البضاعة بأمان" الموثّقة هي `payment.captured` و`order.paid` و`payment_link.paid`، ودي اللي الدرايفر بيرجعها كنجاح.
- **الاسترداد آلة حالات، ومحمي من التكرار.** `POST /v1/payments/{pay_id}/refund` بيتحرك pending -> processed | failed، فالدرايفر بيرجع pending إلا لو الرد نفسه قال processed. وهيدر `X-Refund-Idempotency` الموثّق بيتبعت بمفتاح ثابت، فإعادة نفس الاسترداد مبتعملش استرداد تاني.
- **الإشعارات بتاعتك إنت.** Razorpay بيعرض يبعت SMS/إيميل للعميل عن الرابط؛ الدرايفر بيقفل ده، تطبيقك هو صاحب التواصل مع عملائه.

المبالغ بأصغر وحدة برضه، `50000` يعني 500.00 روبية. متجرب على بيانات مسجلة بس، مفيش حساب Razorpay حقيقي شغّال لسه.

## Mercado Pago

Mercado Pago هو سادس درايفر دولي ومتخصص أمريكا اللاتينية (الأرجنتين والبرازيل والمكسيك وتشيلي وكولومبيا وبيرو وأوروجواي)، على منتج Checkout Pro المستضاف.

```dotenv
MERCADOPAGO_ACCESS_TOKEN=APP_USR-...                  # TEST-... للتجربة، نفس الـ host
MERCADOPAGO_WEBHOOK_SECRET=...                        # من Your integrations -> Webhooks
MERCADOPAGO_SUCCESS_URL=https://your-app.test/checkout/done
```

```php
$session = Paykit::gateway('mercadopago')->createPayment($request);

return redirect()->away($session->checkoutUrl); // الـ init_point
```

أربع تفاصيل مهمة في Mercado Pago:

- **الوحدات بتتقلب.** تقريباً كل درايفر تاني بياخد أصغر وحدة؛ الاتفاق الموثّق عند Mercado Pago هو الوحدة الكبرى بالكسور العشرية، `850.5` يعني 850.50 ريال برازيلي، في الـ preferences والاسترداد بالظبط. الدرايفر بيحوّل، و`Money` بتاعتك زي ما هي.
- **حوّل على init_point، أبداً sandbox_init_point.** رد الـ preference فيه الاتنين؛ والتوثيق صريح إن رابط الساندبوكس مش هو اللي بتبعت العميل عليه.
- **الإشعار إشارة مش حالة.** جسم الـ webhook فيه بس `{type: "payment", data: {id}}` من غير أي status. بعد التحقق من التوقيع، الدرايفر بيجيب `GET /v1/payments/{id}` وبيبلّغ بالنتيجة، ودي بالظبط الممارسة الموثّقة.
- **التوقيع بيوقّع مانيفست مش الجسم.** هيدر `x-signature` فيه `ts=` (بالمللي ثانية) و`v1=`؛ القيمة المتوقعة HMAC-SHA-256 على `id:{data.id};request-id:{x-request-id};ts:{ts};` بسر الـ webhook، بمقارنة ثابتة الزمن، مع سماحية ٣٠٠ ثانية على الطابع الزمني زي الـ SDKs الرسمية.

الاسترداد بياخد بودي فاضي للكامل، ومبلغ بالوحدة الكبرى للجزئي، وهيدر `X-Idempotency-Key` الموثّق بيتبعت معاه. الاسترداد شغال بس على المدفوعات `approved` وفي خلال 180 يوم. متجرب على بيانات مسجلة بس، مفيش حساب Mercado Pago حقيقي شغّال لسه.

## Mollie

Mollie هو سابع درايفر دولي ومتخصص أوروبا (iDEAL وBancontact وSEPA وKlarna وكروت وPayPal وعشرات الوسائل الأوروبية التانية)، على صفحة الدفع المستضافة بتاعته.

```dotenv
MOLLIE_API_KEY=live_...                                # test_... للتجربة، نفس الـ host
MOLLIE_REDIRECT_URL=https://your-app.test/checkout/done
MOLLIE_WEBHOOK_URL=https://your-app.test/webhooks/mollie
```

```php
$session = Paykit::gateway('mollie')->createPayment($request);

return redirect()->away($session->checkoutUrl); // رابط _links.checkout
```

تلات تفاصيل مهمة في Mollie:

- **الوحدات بتتقلب تاني.** زي Mercado Pago، الاتفاق الموثّق عند Mollie هو الوحدة الكبرى، محمولة كنص عشري بخانتين: `{"currency": "EUR", "value": "1000.00"}`. الدرايفر بيحوّل، و`Money` بتاعتك زي ما هي.
- **الـ webhooks مش موقّعة عمد.** الـ POST بيحمل بس `id` بصيغة form-encoded (`tr_...`) من غير status ولا توقيع. النموذج الأمني الموثّق إنك تجيب الدفع على الـ API الموثّق، فمكالمة webhook مزيّفة مستحيل تعلّم أي حاجة إنها مدفوعة: الـ status أصلاً مبيركبش في الـ webhook، والدرايفر دايماً بيجيب قبل ما يبلّغ. والأرقام المجهولة تستاهل رد 200 OK برضه، حسب التوثيق.
- **كل استرداد معاه مبلغ.** مفيش هنا استرداد كامل ببودي فاضي؛ كائن المبلغ مطلوب في الكامل والجزئي بالظبط، فلو طلبت استرداد كامل الدرايفر بيجيب مبلغ الدفع نفسه ويبعته.

مفردات الحالات: `open` و`pending` و`authorized` فلوس لسه ماتحصّلتش، `paid` نجاح، و`canceled` و`expired` و`failed` فشل. متجرب على بيانات مسجلة بس، مفيش حساب Mollie حقيقي شغّال لسه.

## Adyen

Adyen هو تامن درايفر دولي ومتخصص الشركات العالمية، على منتج sessions في Checkout API v71: صفحة مستضافة واحدة، ومئات الوسائل في العالم كله.

```dotenv
ADYEN_API_KEY=AQE...                                   # من Customer Area -> Developers -> API credentials
ADYEN_MERCHANT_ACCOUNT=YourMerchantECOM
ADYEN_HMAC_KEY=44782DEF...                             # من Customer Area -> Developers -> Webhooks -> endpoint بتاعك -> Security (نص hex)
ADYEN_RETURN_URL=https://your-app.test/checkout/done
# لايف: ADYEN_BASE_URL=https://{البادئة-بتاعتك}-checkout-live.adyenpayments.com/v71
```

```php
$session = Paykit::gateway('adyen')->createPayment($request);

return redirect()->away($session->checkoutUrl); // رابط صفحة الدفع المستضافة
```

تلات تفاصيل مهمة في Adyen:

- **رجعنا لأصغر وحدة.** بعد اتفاقي الوحدة الكبرى عند Mercado Pago وMollie، المبالغ الموثّقة عند Adyen بأصغر وحدة تاني: `1130` يعني 11.30 يورو، في الجلسات والاسترداد بالظبط. الدرايفر بيحوّل، و`Money` بتاعتك زي ما هي.
- **التوقيع بيوقّع حمولة متصلة بنقطتين، مش الجسم.** كل عنصر في الـ webhook القياسي حاطط `additionalData.hmacSignature` وهو base64(HMAC-SHA-256 على `pspReference:originalReference:merchantAccountCode:merchantReference:value:currency:eventCode:success`) بمفتاح HMAC بعد فك ترميزه من hex. الدرايفر بيأكد كل عنصر في الدفعة قبل ما يقرأ أي عنصر، والمثال المحسوب في التوثيق الرسمي نفسه متغطى كاختبار.
- **الاسترداد آسنكروني.** `POST /v71/payments/{pspReference}/refunds` (مع هيدر `Idempotency-Key` الموثّق) بيأكد الاستلام بس؛ النتيجة بتيجي في webhook `REFUND`، فالاسترداد بيفضل pending لحد ما ييجي. المبلغ مطلوب في كل استرداد، مفيش استرداد كامل ببودي فاضي، وAdyen بيحسم الحالة بالـ webhook فمفيش `fetchPaymentStatus()` هنا.

متجرب على بيانات مسجلة بس، مفيش حساب Adyen حقيقي شغّال لسه.

## Flutterwave

Flutterwave هو تاسع درايفر دولي ومتخصص أفريقيا بعد الأربع دول بتوع Paystack (نيجيريا وغانا وكينيا وجنوب أفريقيا وأوغندا ورواندا وتنزانيا وغرب أفريقيا الفرانكوفونية)، على منتج Checkout المستضاف بتاعه.

```dotenv
FLUTTERWAVE_SECRET_KEY=FLWSECK-...                         # FLWSECK_TEST-... على جانب التجربة، نفس الهوست
FLUTTERWAVE_SECRET_HASH=...                                # Dashboard -> Settings -> Webhooks
FLUTTERWAVE_REDIRECT_URL=https://your-app.test/checkout/done
FLUTTERWAVE_PAYMENT_OPTIONS=card, ussd, mobilemoneyghana   # اختياري
```

```php
$session = Paykit::gateway('flutterwave')->createPayment($request);

header('Location: '.$session->checkoutUrl);
```

أربع تفاصيل مهمة في Flutterwave:

- **الوحدة الكبرى تاني.** زي Mercado Pago وMollie، المبلغ الموثّق بالوحدة الكبرى: `7500` يعني 7,500 نيرة، في الدفع والاسترداد بالظبط. المبالغ الصحيحة بتتبعت أرقام صحيحة واللي فيها كسور بتتبعت كنص عشري، فمفيش مبلغ بيتقرّب من خلال float.
- **الـ webhook بيثبت مين بعت، والـ API بيثبت إيه اللي حصل.** مفيش HMAC: Flutterwave بيرجّع الـ secret hash اللي ظبطته في الداشبورد زي ما هو في هيدر `verif-hash`. الدرايفر بيقارنه مقارنة ثابتة الزمن وبعدين بيقرا العملية تاني بـ `GET /v3/transactions/{id}/verify`، وده اللي التوثيق بيقوله قبل ما تدّي قيمة. الدفع الفاشل بييجي كمان كـ `charge.completed`، فالحالة بتتقرا من البيانات مش من اسم الحدث.
- **استرداد مكتوب عليه `completed` مش معناه خلص.** المفردات الموثّقة صريحة: `completed` يعني الاسترداد بدأ ومستني الصرف؛ بس `completed-mpgs` و`completed-bank-transfer` و`completed-momo` و`completed-offline` و`completed-preauth` خلصوا فعلًا وبيتحوّلوا لـ refunded. أي حاجة تانية بتفضل pending، و`failed` فشل.
- **إشعارات الاسترداد شكل تاني.** بتيجي ككائن PascalCase مسطّح من غير حقل `event`، وبتتحسم بنفس الطريقة: `GET /v3/refunds/{id}`. ومفيهاش عملة، فالمبلغ بيوصف بعملة `FLUTTERWAVE_CURRENCY` (الافتراضي NGN).

الاسترداد بياخد رقم العملية (`data.id`)؛ ولو مابعتش مبلغ يبقى استرداد كامل. متجرب على بيانات مسجلة بس، مفيش حساب Flutterwave حقيقي شغّال لسه.

## PayTabs

PayTabs هو عاشر درايفر دولي ومعالج الخليج نفسه: مرخّص محليًا في السعودية والإمارات ومصر وعمان والأردن والكويت وقطر والمغرب والعراق، فهو اللي تاجر خليجي يقدر يفتح حساب معاه فعلًا، في وقت Stripe مالهاش حسابات تجار في مصر ولا معظم الخليج.

```dotenv
PAYTABS_PROFILE_ID=987654
PAYTABS_SERVER_KEY=...                              # Dashboard -> Developers -> Key management
PAYTABS_BASE_URL=https://secure-egypt.paytabs.com    # هوست المنطقة بتاعتك؛ الغلط منه بيفشل التوثيق
PAYTABS_CALLBACK_URL=https://your-app.test/paykit/webhooks/paytabs
PAYTABS_RETURN_URL=https://your-app.test/checkout/done
```

```php
$session = Paykit::gateway('paytabs')->createPayment($request);

header('Location: '.$session->checkoutUrl);
```

أربع تفاصيل مهمة في PayTabs:

- **المنطقة جزء من بيانات الاعتماد.** كل نداء بيروح لهوست البروفايل بتاعك (`secure-egypt`، `secure-saudi`، `secure-oman`، وغيرها)؛ نفس المفتاح على هوست منطقة تانية بيفشل التوثيق. دي إعدادات، مش ثابت في الكود.
- **الـ callback موقّع على البودي الخام.** هيدر `Signature` هو HMAC-SHA-256 بنظام hex على نفس البايتات اللي PayTabs بعتها، بمفتاح الـ Server Key. صفحة الرجوع في المتصفح موقّعة بطريقة تانية (الحقول مرتّبة ومُرمّزة ومتجاهلة الفاضي)، فالدرايفر بيوفّر `verifyReturnSignature()` للعرض بس، ولسه الـ callback هو الدليل الوحيد.
- **الـ hold والـ pending مش مدفوع.** المجموعة الموثّقة: `A` متأكد، `H` محجوز لمراجعة مكافحة الغش، `P` معلّق (وسائل كاش، أو استرداد بمعالجة يدوية)، `V` ملغي، `E` خطأ، `D` مرفوض، `X` منتهي. اللي بينجح هو `A` بس؛ و`H` و`P` بييجوا pending، وأي كود برّا المجموعة بيترفض مش بيتخمّن.
- **الاسترداد محتاج مبلغ.** مفيش نداء "استرد كل حاجة": ابعت `Money`، ومايزيدش عن العملية الأصلية. و`P` في الاسترداد معناها إن PayTabs بيعالجها يدوي.

الدفع والاسترداد بيحملوا `tran_ref` بتاع PayTabs؛ ومرجعك بيمشي معاهم كـ `cart_id`. متجرب على بيانات مسجلة بس، مفيش حساب PayTabs حقيقي شغّال لسه.


## Klarna

Klarna هو الداريفر الدولي الحادي عشر ومتخصص التقسيط: السويد والدول الاسكندنافية، ومعظم أوروبا، وبريطانيا، وأمريكا. وهو كمان الداريفر الوحيد اللي صفحة دفع مكتملة فيه مش آخر الحكاية. Klarna بتوثّق خطوة تالتة، تثبيت الأوردر، ولحد ما النداء ده يحصل العميل يكون فوّض بس مفيش فلوس اتخصمت.

```dotenv
KLARNA_BASE_URL=https://api.playground.klarna.com    # https://api.klarna.com في الحقيقي
KLARNA_USERNAME=...                                   # من بوابة التاجر -> Settings -> API credentials
KLARNA_PASSWORD=...
KLARNA_PURCHASE_COUNTRY=SE
KLARNA_LOCALE=en-SE
KLARNA_CURRENCY=SEK
KLARNA_RETURN_URL=https://your-app.test/checkout/done
KLARNA_CALLBACK_URL=https://your-app.test/paykit/webhooks/klarna
KLARNA_CALLBACK_TOKEN=...                             # نص عشوائي طويل بتولّده انت
```

```php
$session = Paykit::gateway('klarna')->createPayment($request);

header('Location: '.$session->checkoutUrl);
```

أربع تفاصيل مهمة في Klarna:

- **التفويض مش فلوس.** `createPayment()` بتنشئ جلسة الدفع والصفحة المستضافة المبنيّة عليها، وبترجّع التحويل. لما العميل يرجع على رابط `success`، Klarna بتكون حطّت `authorization_token` هناك، ولازم تنادي `placeOrder($token, $request)` في خلال ٦٠ دقيقة. النداء ده هو اللي بيعمل الأوردر اللي بتتحصّل عليه، و`order_id` بتاعه هو المدخل الوحيد اللي الاسترداد بياخده. `placeOrder()` بترجّع `OperationResult`: `REJECTED` فشل، `PENDING` يفضل معلّق، وأي حاجة تانية نجاح. مفيش `fetchPaymentStatus()` ومفيش webhook بيعوّض الخطوة دي، فالدرايفر بيقول كده بدل ما يتعامل مع الـ redirect كأنه بيعة.
- **الـ callback بيتأمّن بتوكن لمرة واحدة، مش بتوقيع.** Klarna بتبعت `{event_id, session}` على رابط `status_update` بتاعك ومش موثّقة أي HMAC. الطريقة الموثّقة هي سر لمرة واحدة لكل جلسة جوّه الرابط: ظبّط `KLARNA_CALLBACK_TOKEN`، والدرايفر بيضيفه على رابط `status_update`، ويقارنه بزمن ثابت، وبعدها بيقرا الجلسة تاني من الـ API الموثّق. أي بوست من غير التوكن الصح بيترفض قبل أي نداء API، والبوست اللي معاه التوكن الصح برضه مايقدرش يخترع حالة، لأن قراءة الـ API هي اللي بتحسم. الجلسة مفيهاش مبلغ، فـ `WebhookEvent` بيرجّع `0`: قارن المبالغ من `placeOrder()`، مش من الـ callback.
- **الوحدة الصغرى، وسوق انت بتسمّيه.** `9500` يعني 95.00 كرونة سويدية. الجلسة كمان بتحمل `purchase_country` و`locale`، لأن Klarna بتسعّر التقسيط حسب السوق: ظبّطهم على السوق اللي بتبيع فيه فعلًا، مش على القيمة الافتراضية.
- **الاسترداد محتاج مبلغ ورقم أوردر Klarna.** `refunded_amount` مطلوب ومايزيدش عن اللي اتحصّل، والأوردر بيتعنون بـ `order_id` اللي رجع من `placeOrder()`، مش بمرجعك. وهيدر `Klarna-Idempotency-Key` الموثّق بيتبعت، فالاسترداد اللي بيتكرر يفضل استرداد واحد.

الدفع والاسترداد بيحملوا أرقام Klarna نفسها؛ ومرجعك بيمشي معاهم كـ `merchant_reference1`. متجرب على بيانات مسجلة بس، مفيش حساب Klarna حقيقي شغّال لسه.

## Square

Square هو الداريفر الدولي التاني عشر: حساب واحد بيغطي أمريكا وكندا وبريطانيا وأيرلندا وأستراليا واليابان وفرنسا وإسبانيا، على منتج Checkout المستضاف. بتنشئ رابط دفع، وتبعته للعميل، والدفع بييجي في إشعار.

```dotenv
SQUARE_BASE_URL=https://connect.squareup.com            # ساندبوكس: https://connect.squareupsandbox.com
SQUARE_ACCESS_TOKEN=...                                  # Developer Console -> التطبيق بتاعك -> Access token
SQUARE_LOCATION_ID=L88917AVBK2S5
SQUARE_SQUARE_VERSION=2026-11-18                         # نسخة الـ API اللي بتثبّتها
SQUARE_SIGNATURE_KEY=...                                 # Webhooks -> الاشتراك بتاعك
SQUARE_NOTIFICATION_URL=https://your-app.test/paykit/webhooks/square
SQUARE_RETURN_URL=https://your-app.test/checkout/done
```

```php
$session = Paykit::gateway('square')->createPayment($request);

header('Location: '.$session->checkoutUrl);
```

أربع تفاصيل مهمة في Square:

- **رابط الإشعار جزء من التوقيع.** Square بتوقّع رابط الإشعار وبعده البودي الخام بـ HMAC-SHA-256 بمفتاح التوقيع بتاع الاشتراك، بترميز base64، في هيدر `x-square-hmacsha256-signature`. عشان كده `SQUARE_NOTIFICATION_URL` لازم يطابق الرابط اللي سجّلته حرف بحرف، بالمخطط والهوست، وإلا كل تحقق توقيع هيفشل. الدرايفر بيقارن بزمن ثابت، بيرفض أي بودي مش شايف بايتاته الخام، وبعدها بيقرا الدفع تاني من الـ API: الإشعار إشارة، والقراءة هي الحقيقة.
- **الدفعة `APPROVED` مش فلوس متحصّلة.** الحالات الموثّقة هي `APPROVED` و`PENDING` و`COMPLETED` و`CANCELED` و`FAILED`. بس `COMPLETED` بتيجي مدفوعة؛ `APPROVED` و`PENDING` معلّقة، والاتنين التانيين فشل، وأي حالة برّا المجموعة بتترفض مش بتتخمّن.
- **مرجعك بيرجع في ملاحظة الدفع.** Square بتنقل `note` بتاع الرابط على الدفع الناتج، فالدرايفر بيبعت مرجعك هناك وبيقراه من الدفع، عشان الـ callback يتطابق مع أوردرك من غير جدول إضافي.
- **الاسترداد محتاج مبلغ ورقم الدفع.** `amount_money` مطلوب في كل استرداد ومايزيدش عن المتبقي من الدفع؛ والاسترداد مورد لوحده بيتعنون برقم الدفع بتاع Square، وبيرجع `PENDING` لحد ما Square توافق. ومفتاح الـ idempotency متظبّط جوّه حد الـ 45 حرف بتاع Square.

الاسترداد كمان بييجي كإشعارات `refund.created` / `refund.updated`، والدرايفر بيقراها: `APPROVED` يعني مسترد، `PENDING` معلّق، `REJECTED` و`FAILED` فشل. متجرب على بيانات مسجلة بس، مفيش حساب Square حقيقي شغّال لسه.

## Xendit

Xendit هو الداريفر الدولي التالت عشر ومتخصص جنوب شرق آسيا: إندونيسيا والفلبين وماليزيا وتايلاند وفييتنام وسنغافورة، على Payment Sessions بوضع `PAYMENT_LINK` — المنتج اللي وثائق Xendit نفسها بتوجّه التكاملات الجديدة ليه، وInvoice API القديم مذكور عندها تحت "migrate to Payment Session".

```dotenv
XENDIT_BASE_URL=https://api.xendit.co
XENDIT_SECRET_KEY=...                                    # Dashboard -> Settings -> Developers -> API keys
XENDIT_API_VERSION=2024-11-11                            # هيدر النسخة الموثّق
XENDIT_CALLBACK_TOKEN=...                                # Dashboard -> Settings -> Developers -> Webhooks
XENDIT_COUNTRY=ID
XENDIT_CURRENCY=IDR
XENDIT_RETURN_URL=https://your-app.test/checkout/done
XENDIT_CANCEL_URL=https://your-app.test/checkout/cancelled
```

```php
$session = Paykit::gateway('xendit')->createPayment($request);

header('Location: '.$session->checkoutUrl);
```

أربع تفاصيل مهمة في Xendit:

- **التوثيق Basic بالمفتاح السري كاسم مستخدم وباسورد فاضي.** Xendit موثّقة كده بالنقطتين، والدرايفر بيبعتها كده. وكل نداء بيحمل هيدر `api-version`، لأن Xendit بتعمل نسخ للـ API لكل طلب مش لكل هوست.
- **الـ webhooks بتتوثّق بـ `x-callback-token` وبس.** مفيش HMAC تحسبه: Xendit بترجّع التوكن اللي في إعدادات الـ webhooks بتاعتك زي ما هو في الهيدر ده، ووثائقها صريحة إن مقارنته هي الطريقة اللي تعرف بيها إن الإشعار منها. الدرايفر بيقارنه بزمن ثابت، بيرفض التوكن الغايب أو الغلط، وبعدها بيقرا الأحداث الموثّقة بس: `payment_session.completed` و`payment_session.expired`. مفيش جلب للدفعة بعد الـ callback هنا، لأن التوثيق الموثّق في الفلو ده هو التوكن؛ والدرايفر بيعوّض ده بأنه بيرفض أي حالة برّه المجموعة الموثّقة بدل ما يتخمّن.
- **حدث "مكتمل" بيتقارن بحالة الجلسة نفسها.** الحالات الموثّقة هي `COMPLETED` و`ACTIVE` و`EXPIRED` و`CANCELED`: بس `COMPLETED` مدفوعة، `ACTIVE` بتيجي معلّقة، والاتنين التانيين فشل. وأي حدث بيقول مكتمل والجلسة بتقول حاجة تانية بييجي معلّق، مش مدفوع.
- **الاسترداد بيتعنون بـ `payment_id` بتاع Xendit، مش بالجلسة ولا بمرجعك.** webhook الجلسة بيحمل الرقم ده لما الدفع يكتمل، وهو مصدره. المبلغ مطلوب، والسبب enum ثابت مش نص حر: أي كود موثّق تبعته بيعدّي زي ما هو، وأي حاجة تانية بتبقى `REQUESTED_BY_CUSTOMER`. والنتيجة `SUCCEEDED` أو `PENDING` أو `FAILED`، والاسترداد المعلّق بيتحسم بـ webhook بتاعه.

المبالغ بأصغر وحدة في العملة، نفس العُرف في معظم الدرايفرات هنا. متجرب على بيانات مسجلة بس، مفيش حساب Xendit حقيقي شغّال لسه.

## Telr

Telr هو الداريفر الدولي الرابع عشر ومُحصّل خليجي: الإمارات والسعودية والمنطقة، على صفحة الدفع المستضافة. نداء واحد بيعمل الشغل — `POST /gateway/order.json` — بالطريقة `create` للصفحة و`check` لقراءة الحالة.

```dotenv
TELR_BASE_URL=https://secure.telr.com/gateway
TELR_STORE=1234                      # من نظام إدارة التاجر -> رقم المتجر
TELR_AUTH_KEY=...                    # مفتاح التوثيق
TELR_SECRET_KEY=...                  # المفتاح السري اللي توقيع الإشعار بيتعمل بيه
TELR_TEST_MODE=0                     # 1 بيحط صفحة الدفع في وضع الاختبار
TELR_AUTHORISED_URL=https://your-app.test/checkout/done
TELR_DECLINED_URL=https://your-app.test/checkout/declined
TELR_CANCELLED_URL=https://your-app.test/checkout/cancelled
```

```php
$session = Paykit::gateway('telr')->createPayment($request);

header('Location: '.$session->checkoutUrl);
```

أربع تفاصيل مهمة في Telr:

- **توقيع الإشعار SHA1 على قايمة حقول ثابتة.** Telr موثّقة إنه المفتاح السري وبعده أربعتاشر حقل بتاع العملية — المتجر والنوع والكلاس وعلامة الاختبار والمرجع والمرجع السابق وأول مرجع والعملة والمبلغ ورقم السلة والوصف والحالة وكود التوثيق ورسالة التوثيق — متوصّلين بنقطتين بالترتيب ده، والقيم المرمّزة بتتفك الأول، والحقل الغايب بيساهم بقيمة فاضية. الدرايفر بيبني النص ده بالحرف ويقارن بزمن ثابت. فيه `card_check` و`bill_check` و`acquirer_check` لأقسام تانية؛ توقيع العملية هو اللي بيحسم الدفع.
- **`H` مش مدفوعة.** الحالات الموثّقة: `A` مفوّضة، `H` مفوّضة بس معلّقة لمراجعة يدوية، `D` مرفوضة، `C` ملغية، `E` خطأ. بس `A` بتيجي مدفوعة، و`H` معلّقة، وأي حالة برّه المجموعة بتترفض مش بتتخمّن.
- **المبالغ بالوحدة الكبرى كنص عشري.** `95.00` مش `9500`، نفس عُرف Kashier وPayTabs؛ والدرايفر بيصيغ من `Money` بتاعك فمفيش تقريب عبر float.
- **رقم المتجر والمفتاح بيمشوا في البودي مش في هيدر.** ده اللي Telr موثّقاه، وهو إعداد عندنا مش ثابت في الكود.

الاسترداد مش ملفوف: Telr موثّقة على منتج تاني، والدرايفر مابيدّعيش حاجة ماتأسّسش عليها. متجرب على بيانات مسجلة بس، مفيش حساب Telr حقيقي شغّال لسه.

## Viva.com

Viva.com هو الداريفر الدولي الخامس عشر: مُحصّل يوناني بانتشار أوروبي واسع، على Smart Checkout. بتنشئ أمر دفع، وتبعته العميل على صفحة الدفع بتاعته، وViva بتقولك إيه اللي حصل بـ webhook موقّع.

```dotenv
VIVA_BASE_URL=https://api.vivapayments.com             # ديمو: https://demo-api.vivapayments.com
VIVA_ACCOUNTS_URL=https://accounts.vivapayments.com    # ديمو: https://demo-accounts.vivapayments.com
VIVA_CLIENT_ID=...                                     # بيانات عميل Smart Checkout
VIVA_CLIENT_SECRET=...
VIVA_SOURCE_CODE=8362                                  # كود مصدر الدفع الرباعي من تطبيق Viva
VIVA_WEBHOOK_SECRET=...                                # مفتاح توقيع الـ webhook
VIVA_CHECKOUT_URL=https://www.vivapayments.com/web/checkout
VIVA_REQUEST_LANGUAGE=en-GB
```

```php
$session = Paykit::gateway('viva')->createPayment($request);

header('Location: '.$session->checkoutUrl);
```

أربع تفاصيل مهمة في Viva.com:

- **هوستين وتوكن OAuth2.** الأوامر على هوست الـ API، والتوكن على هوست الحسابات: client credentials، بـ `grant_type=client_credentials`، والـ client id والسيكرت Basic auth. الدرايفر بيجيب التوكن مرة لكل نسخة وبيعيد استخدامه.
- **كود الأمر 16 رقم ونص مش رقم.** وثائق Viva صريحة إنه لازم يتعامل كنص، لأن رقم JavaScript مايشيلوش. الدرايفر بيحتفظ بيه نص في كل حتة وبيبني رابط الدفع الموثّق (`?ref={OrderCode}`) منه.
- **الـ webhooks موقّعة على البودي الخام.** `Viva-Signature-256` هو HMAC-SHA-256 بنظام hex على البودي بمفتاح الـ webhook، و`Viva-Signature` نفس الحاجة بـ SHA-1؛ الدرايفر بيفضّل 256 ويرجع لـ 1، بيقارن بزمن ثابت، ويرفض أي بودي مش شايف بايتاته الخام. وبعدها بيقرا الأحداث الموثّقة بس (1796 دفع اتعمل، 1797 استرداد، 1798 دفع فشل، 4865 الأوردر اتحدّث) وبيطلب إن الحدث وحالة العملية `StatusId` يتفقوا — إشعار بيقول نجاح لعملية فاشلة بيترفض مش بيتصدّق.
- **`F` منتهية، وبس `F` فلوس.** الحالات الموثّقة: `F` منتهية، `A` نشطة، `C` متحصّلة، `E` خطأ، `R` مستردة، `X` ملغية: `F` مدفوعة، `A` و`C` معلّقة، `R` مستردة، `E` و`X` فشل، وأي حاجة تانية بتترفض. والمبالغ بتيجي بالوحدة الصغرى والعملة كود ISO رقمي (`978` يعني يورو)، والدرايفر بيحوّله قبل ما يبني `Money`.

الاسترداد مش ملفوف: Viva موثّقة على منتج منفصل والدرايفر ماتأسّسش عليه. متجرب على بيانات مسجلة بس، مفيش حساب Viva حقيقي شغّال لسه.

## PayU

PayU هو الداريفر الدولي السادس عشر، على المنصة الأوروبية secure.payu.com. ده PayU Global مش PayU India، اللي منتج تاني و API تاني: لو انت على المنصة الهندية، الداريفر ده مش بتاعك.

```dotenv
PAYU_BASE_URL=https://secure.payu.com        # ساندبوكس: https://secure.snd.payu.com
PAYU_CLIENT_ID=...                           # من الـ POS في لوحة الإدارة
PAYU_CLIENT_SECRET=...
PAYU_POS_ID=145227
PAYU_SECOND_KEY=...                          # المفتاح التاني للـ POS اللي بيوقّع الإشعارات
PAYU_NOTIFY_URL=https://your-app.test/paykit/webhooks/payu
PAYU_CONTINUE_URL=https://your-app.test/checkout/done
PAYU_CUSTOMER_IP=127.0.0.1
PAYU_LANGUAGE=en
```

```php
$session = Paykit::gateway('payu')->createPayment($request);

header('Location: '.$session->checkoutUrl);
```

أربع تفاصيل مهمة في PayU:

- **التوكن محتاج فورم.** `POST /pl/standard/user/oauth/authorize` بـ `grant_type=client_credentials`، والـ client id والسيكرت في البودي، ومعاهم نوع المحتوى form: وثائق PayU صريحة إنه من غيرهم النداء بيرجع 401. الدرايفر بيجيب التوكن مرة لكل نسخة وبيعيد استخدامه.
- **الإشعارات موقّعة بالمفتاح التاني للـ POS.** هيدر `OpenPayu-Signature` بيحمل `signature=<md5>;algorithm=MD5;content=DOCUMENT`، والتوقيع MD5 على البودي الخام متوصّل بالمفتاح التاني ده. الدرايفر بيقرا الهيدر، بيقارن بزمن ثابت، بيرفض أي بودي مش شايف بايتاته الخام، وبيرفض أي خوارزمية ماتأسّسش عليها بدل ما يقرّبها.
- **بس `COMPLETED` فلوس.** الحالات الموثّقة `PENDING` و`WAITING_FOR_CONFIRMATION` و`COMPLETED` و`CANCELED`: الاتنين الأولانيين معلّقة، و`CANCELED` فشل، وأي حاجة تانية بتترفض. ومرجعك بيمشي كـ `extOrderId` ويرجع في الإشعار.
- **المبالغ بأصغر وحدة في العملة كنصوص.** `"9500"` يعني 95.00 زلوتي. والاسترداد بيسيب المبلغ برّه للاسترداد الكامل وبيبعته للجزئي، زي ما PayU موثّقة بالحرف؛ ولما رد PayU مايقولش إن الاسترداد نهائي، الدرايفر بيرجّع pending بدل ما يدّعي إن فلوس اتحركت.

متجرب على بيانات مسجلة بس، مفيش حساب PayU حقيقي شغّال لسه.

## Tabby

Tabby هو الداريفر الدولي السابع عشر وأول واحد للتقسيط (BNPL): العميل بيتحوّل لصفحة Tabby المستضافة، بيتوافق عليه أو بيترفض هناك، وانت بتعمل capture للدفع بعدها. Tabby شغالة في الإمارات والسعودية، ووثائقها بتقول إن كل نداء لازم يروح على base URL بتاع منطقتك.

```dotenv
TABBY_BASE_URL=https://api.tabby.ai           # السعودية: https://api.tabby.sa
TABBY_SECRET_KEY=sk_test_...                  # أو sk_... في الإنتاج
TABBY_MERCHANT_CODE=merchant-ae
TABBY_WEBHOOK_AUTH_HEADER=X-Auth-Key
TABBY_WEBHOOK_AUTH_VALUE=...                  # القيمة اللي سجلتها عند Tabby
TABBY_SUCCESS_URL=https://your-app.test/checkout/done
TABBY_CANCEL_URL=https://your-app.test/checkout/cancel
TABBY_FAILURE_URL=https://your-app.test/checkout/failed
```

```php
$session = Paykit::gateway('tabby')->createPayment($request);

header('Location: '.$session->checkoutUrl);
```

أربع تفاصيل مهمة في Tabby:

- **Tabby مابتوقّعش الـ webhooks، والدرايفر مابيدّعيش غير كده.** الشيك الموثّق عند Tabby هو هيدر باسمك انت تختاره وقت تسجيل الـ webhook (`X-Auth-Key` بقيمة من عندك). الدرايفر بيقارن الهيدر ده بالقيمة اللي في الإعدادات بزمن ثابت ويرفض أي حاجة تانية. ده كل التوثيق الموثّق، فمفيش ادعاء بأقوى من كده.
- **`AUTHORIZED` مش فلوس.** Tabby بتعمل authorize، وبس الدفعة اللي اتعملها capture بتبقى `CLOSED` وبتتسوّى ليك. الدرايفر بيرجّع `AUTHORIZED` معلّقة، وبيدعم الـ capture (`POST /api/v2/payments/{id}/captures`)، وبيعتبر `CLOSED` مدفوعة. Tabby ممكن تعمل capture تلقائي بعد 21 يوم، وده سبب إنك تعمل capture مش سبب تسيبه.
- **الحالات بتيجي بإملاءين.** الـ webhooks بتبعت lowercase (`authorized`)، وendpoint الاستعلام بيرجّع uppercase (`AUTHORIZED`). الاتنين مقروءين. المجموعة الموثّقة مقفولة — `CREATED` و`AUTHORIZED` و`CLOSED` و`REJECTED` و`EXPIRED` — وأي حاجة تانية بتترفض.
- **المبالغ نصوص عشرية مش أصغر وحدة.** `"340.00"` يعني 340 درهم، والعملات الموثّقة `AED` و`SAR`. والاسترداد دايمًا بيحمل مبلغه: Tabby ماعندهاش استرداد كامل من غير مبلغ، فالطلب من غير مبلغ بيترفض قبل ما أي نداء يتبعت.

متجرب على بيانات مسجلة بس، مفيش حساب Tabby حقيقي شغّال لسه.

## Tamara

Tamara هو الداريفر الدولي الثامن عشر وتاني واحد للتقسيط، للسعودية والإمارات والبحرين والكويت وعُمان. الـ checkout مستضاف، بس في خطوة Tabby ماعندهاش: بعد ما Tamara توافق على الأمر، لازم تأكّده انت قبل ما يتحسب مدفوع.

```dotenv
TAMARA_BASE_URL=https://api.tamara.co          # ساندبوكس: https://api-sandbox.tamara.co
TAMARA_API_TOKEN=...
TAMARA_NOTIFICATION_TOKEN=...                  # مفتاح HS256 اللي Tamara بتوقّع بيه الـ webhooks
TAMARA_COUNTRY_CODE=SA
TAMARA_LOCALE=en_US
TAMARA_SUCCESS_URL=https://your-app.test/checkout/done
TAMARA_FAILURE_URL=https://your-app.test/checkout/failed
TAMARA_CANCEL_URL=https://your-app.test/checkout/cancel
```

```php
$session = Paykit::gateway('tamara')->createPayment($request);

header('Location: '.$session->checkoutUrl);
```

أربع تفاصيل مهمة في Tamara:

- **الإشعارات JWT مش توقيع على البودي.** Tamara بتبعت `tamaraToken` في `Authorization: Bearer` وكمان في query parameter اسمه `tamaraToken`. ده JWT بـ HS256 متوقّع بمفتاح الإشعارات بتاعك. الدرايفر بيتحقق من التوقيع بـ `hash_hmac` ومقارنة ثابتة الزمن، ويتشيك على الانتهاء، ويرفض أي خوارزمية تانية بدل ما يقبل توكن من غير توقيع.
- **`approved` مش مدفوعة.** وثائق Tamara صريحة إن الأمر بيبقى مدفوع عند `authorised`، وإنك بتنده `POST /orders/{order_id}/authorise` بعد إشعار الموافقة (إلا لو الـ auto-authorisation شغّال على حسابك). الدرايفر بيرجّع `approved` معلّقة وبيكشف النداء ده كـ `authorise()`، فمفيش حاجة بتتسلّم قبل ما يتعمل.
- **المبالغ بوحدات رئيسية في object.** `{"amount": 300, "currency": "SAR"}`، بمنزلتين عشريتين افتراضيًا و3 لـ BHD وKWD وOMR. والعملات اللي Tamara بتشتغل بيها، و`country_code` واحد من `SA` و`AE` و`BH` و`KW` و`OM`.
- **الـ capture مش متغلّف.** نداء الـ capture عند Tamara بيطلب أصناف الأمر معاه. ده سطح أكبر من اللي الدرايفر بيدّعيه، فسايبه لنداء بتعمله انت على الـ API الموثّق، والـ README بيقول كده بدل ما يدّعي غير كده. والاسترداد بيطلب مبلغه: Tamara ماعندهاش استرداد كامل من غير مبلغ.

متجرب على بيانات مسجلة بس، مفيش حساب Tamara حقيقي شغّال لسه.

## الدفع اليدوي: فودافون كاش وإنستاباي

فودافون كاش وإنستاباي مفيش لهم API تجار، فالطريقة الصادقة لقبولهم هي الطريقة اللي المحلات المصرية بتعملها فعلاً: العميل يحوّل على محفظتك أو عنوان إنستاباي بتاعك، يقولك رقم العملية أو يرفع صورة التحويل، وحد من فريقك يأكد إن الفلوس وصلت. الباكدج بيوفّر ده كدرايفر اسمه `manual`.

ده مش بوابة، ومفيش فيه حاجة أوتوماتيك: القرار النهائي لبني آدم. اللي الباكدج بيعمله هو الجزء الممل والخطير مرة واحدة: مرجع محدش يقدر يخمّنه، مبلغ العميل مش قادر يغيّره، مكان خاص لإيصالات التحويل، ونفس حدث `PaymentSucceeded` اللي البوابات بتطلقه.

```dotenv
PAYKIT_VODAFONE_CASH_NUMBER=01000000000
PAYKIT_INSTAPAY_HANDLE=merchant@instapay
PAYKIT_MANUAL_PANEL_ABILITY=manage-payments
```

```php
$session = Paykit::createPayment($request->withMethod('vodafone_cash'), 'manual');

$session->paymentReference;      // MAN-7F3K9QX2AB، الكود اللي العميل بيقوله
$session->raw['account'];        // الفلوس بتروح فين
$session->raw['amount'];         // "250.00 EGP"
$session->raw['instructions'];   // جملة واحدة تعرضها للعميل زي ما هي
```

الرحلة:

1. **إنت بتفتح الدفعة.** `Paykit::createPayment($request, 'manual')` بيكتب صف في الجدول وبيرجّع المرجع والحساب والمبلغ. اعرضهم على العميل.
2. **العميل بيحوّل وبيقول.** `POST /paykit/manual/{reference}/proof` بياخد `transfer_reference` وملف `proof` اختياري. المرجع هو وسيلة التحقق الوحيدة، فبيتولّد غير قابل للتخمين والراوت عليه rate limit.
3. **إنت بتقرر.** `GET /paykit/manual/panel` بيعرض اللي لسه مفتوح، والإيصال ورا لينك محمي بالصلاحية. الموافقة بتطلق `PaymentSucceeded` والرفض بيطلق `PaymentFailed`، والاتنين بالمبلغ المخزّن في الصف، مش اللي جاي في الفورم.

انشر الـ migration واعمل migrate (الجدول `paykit_manual_payments`)، والـ views قابلة للنشر لو عايز تغيّر شكل اللوحة:

```bash
php artisan vendor:publish --tag=paykit-migrations
php artisan vendor:publish --tag=paykit-views
php artisan migrate
```

**اللوحة مقفولة افتراضيًا.** راوتسها بتتسجّل بس لما `paykit.drivers.manual.panel.ability` يحدد اسم Gate ability، وكل طلب لازم يكون من مستخدم مسجّل دخول وبيعدّي الـ ability دي:

```php
Gate::define('manage-payments', fn (User $user) => $user->is_admin);
```

حاجات الدرايفر بيرفضها بالقصد:

- **مبلغ من الطلب.** الموافقة بتتجاهل `amount` و`amount_minor` و`currency` و`status`؛ الصف المخزّن هو المصدر الوحيد.
- **قرار تاني لنفس الدفعة.** الموافقة مرتين بتطلق حدث واحد بس. والموافقة على دفعة مرفوضة بترجع برسالة رفض، وكمان دفعة منتهية من غير إيصال. أما دفعة الإيصال بتاعها وصل خلاص فممكن تتقرر بعد انتهاء المدة، لأن بني آدم معاه الدليل.
- **باب مقفول من غير مفتاح.** دفعة مرفوضة أو منتهية يقدر بني آدم يرجّعها (`ManualPayments::reopen` أو زرار Reopen في اللوحة)، فمرجع متكتوب غلط أو رقم إيصال حد غريب ساب بيه العميل مايقفلش على العميل الحقيقي. الدفعة المقبولة نهائية: الرجوع فيها استرداد، والدرايفر اليدوي مابيعملش استرداد.
- **إيصال علني.** الملفات بتتخزن على الـ disk الخاص (‏`local` افتراضيًا) وبتتقدّم من اللوحة بس، ولمين بيعدّي الـ ability بس.
- **webhook مزيف.** `verifyAndParseWebhook()` في الدرايفر ده بيرمي استثناء: مفيش بوابة هنا تتوثق، وادّعاء غير كده هو الثغرة نفسها.

### الحدود والانتهاء وأدوات المراجعة (v0.2.1)

كل ده مقفول لحد ما تفتحه: مفيش حاجة شغالة افتراضيًا.

- **الحدود.** `methods.{method}.min_minor` و`max_minor` بيرفضوا دفعة برّه النطاق وقت إنشائها.
- **الانتهاء.** جدول الأمر `php artisan paykit:manual:expire` (مثلاً كل 5 دقايق). الدفعات المتأخرة بتبقى `expired` وبتطلق `PaymentFailed`. دفعة مستنية قرار حد (`awaiting_review`) بتتساب لوحدها إلا لو فعّلت `expire_awaiting_review`.
- **مرجع تحويل واحد لدفعة واحدة.** مرجع اتربط بدفعة بيترفض على غيرها (راوت الإثبات بيرد 409). شغّل الـ migration الجديد؛ بيضيف unique index على `transfer_reference`، فنضّف المراجع المكررة قبله لو عندك.
- **أكتر من حساب.** اديّ الطريقة `accounts` (قايمة أرقام) بدل `account`؛ كل دفعة جديدة بتروح للحساب اللي عليه أقل دفعات مفتوحة.
- **سجل المراجعة** (`PAYKIT_MANUAL_AUDIT=true`). سجل بيتضاف عليه بس في `paykit_manual_events` (اتفتحت، اتبعت إثبات، اتوافق عليها، اترفضت، انتهت) ومين عمل إيه. اللوحة بتعرضه على `GET {panel}/{reference}/history`.
- **تنبيهات المراجعة.** الحدث `Paykit\Events\ManualPaymentAwaitingReview` بيتطلق لما العميل يبعت إثبات. اسمعه عشان تبعت إيميل أو رسالة Slack أو إشعار. الباكدج نفسه مبيبعتش حاجة.
- **حالة العميل** (`PAYKIT_MANUAL_STATUS=true`). `GET /paykit/manual/{reference}/status` بيرجّع `status` و`reference` و`amount` و`expires_at` عشان صفحتك تعمل polling. مفيش غير كده: لا حساب ولا اسم ولا تليفون.
- **إضافات اللوحة**، كل واحدة بمفتاح لوحدها: `panel.search` (المرجع، الطلب، مرجع التحويل، التليفون، الاسم) و`panel.export` (CSV؛ الخلايا اللي بتبدأ بـ `=` أو `+` أو `-` أو `@` بتتعطّل عشان اسم عميل ميشتغلش كمعادلة في إكسل). فلتر المنتهي موجود دايمًا.
- **حذف الإيصالات القديمة.** الإيصال بيانات شخصية؛ جدول الأمر `php artisan paykit:manual:prune-proofs --days=30` عشان يمسح إيصالات الدفعات المتقفولة الأقدم من 30 يوم. الدفعات المفتوحة مابيتلمسش.
- **لغة اللوحة.** اللوحة بتتبع لغة التطبيق؛ حدّد `PAYKIT_MANUAL_PANEL_LOCALE=ar` لو عايز اللوحة عربي من اليمين للشمال (ومعاها رسايل القرارات) والتطبيق نفسه إنجليزي. اعمل publish للـ `paykit-lang` لو حابب تعدّل الصياغة.
- **`InstaPayLink::canonical($link)`** بتتحقق بصرامة من لينك `https://ipn.eg/S/{handle}`. الصيغة دي جاية من وصف طرف تالت مش من إنستاباي، فقارنها بلينك بيطلعه تطبيقك. ولينك إنستاباي مبيشيلش المبلغ.

**مش في الإصدار ده: التأكيد التلقائي من رسايل SMS.** مطابقة رسالة "استلمت فلوس" متحوّلة مع دفعة (endpoint موقّع، ومطابقة، وpatterns اختيارية لرسايل فودافون كاش وبنوك إنستاباي، ومبلغ فريد) اتبنت وبعدين اتشالت من الإصدار لأنها لسه ما اتجرّبتش على رسالة وصلت لموبايل حقيقي. محفوظة في الفرع `feature/sms-ingest` وهترجع بعد ما نجرّبها على رسايل حقيقية.

## المحافظ والتقسيط وميزة وإنستاباي

مفيش واحدة منهم بوابة ليها API تجار معلن لوحدها. دول وسائل دفع البوابات الأربعة فوق بتعرضها أصلاً، والباكدج بيوصلها بالطريقة اللي كل بوابة بتوثّقها: integration ID أو نص الوسائل المسموحة أو اللي حسابك مفعّله.

| عايز تقبل إيه | الباكدج بيعملها إزاي |
| --- | --- |
| **فودافون كاش، أورنج كاش، e& money، We Pay، محافظ البنوك** | Paymob: integration ID من نوع Mobile Wallet في `PAYMOB_INTEGRATION_IDS`. Kashier: `KASHIER_ALLOWED_METHODS=card,wallet`. |
| **valU وSouhoola وForsa وAman وSympl وTRU** (تقسيط) | Paymob: integration ID لكل مزوّد، مفعّل على حسابك. Kashier: `KASHIER_ALLOWED_METHODS=bnpl[valu]`، وبنفس الصيغة `bank_installments[qnb]`. |
| **كروت ميزة** | ميزة هي شبكة الكروت المصرية، فبتمشي على integration الكارت في أي بوابة بتستخدمها. درايفر فوري مش بياخد كروت أصلاً. |
| **محفظة ميزة / QR** | Geidea: فعّل ميزة على حسابك وهتظهر في صفحة الدفع، وGeidea موثّقة تدفق محفظة ميزة بالـ QR. |
| **إنستاباي** | اسأل Paymob أو Kashier إذا كان مفعّل على حسابك، واستخدم الـ integration ID أو الوسيلة اللي يدوهالك. |

حاجتين لازم تتقال بوضوح:

- **إنستاباي مفيش لها API تجار معلن.** تابعة لشركة المدفوعات الوطنية، والانضمام بيتم عن طريق بنكك أو أكوايرر، ومفيش واجهة HTTP موثّقة للتجار.
- **فودافون كاش وباقي المحافظ نفس الحكاية من المصدر.** الوصول عن طريق aggregator أو بنك أو PSP، مش API مطوّرين معلن. البوابات اللي فوق هي الطريق المدعوم.

عشان كده الباكدج مش بيطلّع درايفر بوابة وهمي لأي منهم. ولو معندكش حساب بوابة خالص، [الدرايفر اليدوي](#الدفع-اليدوي-فودافون-كاش-وإنستاباي) هو الطريق: تحويل على محفظتك أو عنوان إنستاباي، وتأكيد من حد من فريقك. ولو أي شركة منهم نشرت API تجار، الدرايفر بيبقى تنفيذ لـ `Paykit\Contracts\Gateway` وخلاص.

## اللي مش موجود في 0.1

- **مفيش capture على Geidea.** كابتشر Paymob مغلّف لكروت الـ Auth. Geidea بتذكر تدفّق capture بس مفيش وصف إندبوينت منشور، فمش بنخمّن.
- **مفيش كروت محفوظة.** Card-token callback ليه قائمة حقول HMAC مختلفة ومش مدعوم.
- **callback نوع POST بس.** رد GET (Transaction Response) مش بيتقرأ.
- **مفيش capture على Kashier.** الاسترداد والإلغاء مغلّفين؛ الكابتشر لأ.
- **مفيش كارت ولا محفظة في فوري.** أرقام دفع بس، للأسباب اللي فوق.
- **مفيش إلغاء ولا كروت محفوظة على Geidea.** الاسترداد مغلّف؛ Geidea بتذكر Void للمدفوعات المصرّح بها وغير المحصّلة بس، ومفيش وصف إندبوينت منشور، فمش بنخمّن.
- **مفيش استرداد ولا إعادة قراءة للعملية في Viva.com.** Viva موثّقة الاسترداد في مكان تاني، ووثائقها بتوجّه لحقول الـ webhook (كود الأمر ورقم العملية والحالة والمبلغ) مش لإعادة قراءة، وده اللي الدرايفر بيتحقق منه.
- **مفيش استرداد في Telr.** Telr موثّقة الاسترداد على منتج تاني، فالدرايفر بياخد المدفوعات ويقرا الحالة بس بدل ما يدّعي مسار استرداد ماتأسّسش عليه.
- **مفيش إعادة قراءة للدفعة في Xendit.** Xendit موثّقة توكن callback مش HMAC في الفلو ده، والدرايفر مابيجيبش الدفعة بعد كده؛ لو عايز نظرة تانية قبل التسليم، نادي API Xendit من تطبيقك.
- **مفيش capture ولا void في Square.** الـ Payments API بتاعة Square بتقدر تكمّل capture مؤجّل؛ الباكدج بيلف الاسترداد بس، فالدفعة `APPROVED` بتفضل pending هنا.
- **مفيش capture ولا قراءة أوردرات في Klarna.** الـ Order Management API بتاعت Klarna بتعمل capture وبتقرا الأوردرات كمان؛ الباكدج بيلف الاسترداد بس، وخطوة تثبيت الأوردر سايبها لـ `placeOrder()`.
- **تعامل الـ null في الـ HMAC اجتهاد.** Paymob مش موضحة إزاي بتحوّل الـ `null` لنص. الباكدج بيعتبرها نص فاضي، وده سلوك PHP الافتراضي. لو callback فيه حقل null فشل في التحقق، سجّل الـ payload الخام وجرّبه على أداة HMAC بتاعتهم.
- **مفيش إعادة محاولة تلقائية.** التايم أوت بيرجع `GatewayException` بتقول إن النتيجة مجهولة. أعد محاولة إنشاء الدفع بنفس مفتاح الـ idempotency؛ وما تعيدش محاولة استرداد بشكل أعمى.

## بوابة جديدة

```php
Paykit::extend('fawry', fn ($app) => new FawryGateway($app['config']['paykit.drivers.fawry']));
```

أي درايفر بينفّذ `Paykit\Contracts\Gateway`: `name()` و`createPayment()` و`verifyAndParseWebhook()`.

الاسترداد والإلغاء والكابتشر كونتراكتات اختيارية منفصلة. نفّذ `SupportsRefunds` أو `SupportsVoids` أو `SupportsCapture` على الدرايفر بتاعك، و`Paykit::refund()` و`Paykit::void()` و`Paykit::capture()` هيوصلوا له؛ والدرايفر اللي مش منفّذ واحد منهم هيفضل يرمي `UnsupportedOperationException` عليه.

## الاختبارات

### اختبار الـ checkout بتاعك بـ `Paykit::fake()`

اختبارات تطبيقك مش محتاجة مفاتيح بوابات ولا شبكة. `Paykit::fake()` بيستبدل كل درايفر ببديل بيسجّل: `createPayment` بيرد بجلسة على رابط fake واضح، والاسترداد والإلغاء والـ capture بيردّوا نجاح، وكل نداء بيتسجّل عشان التأكيدات.

```php
use Paykit\Facades\Paykit;

it('starts a Paymob payment for a new order', function () {
    $fake = Paykit::fake();

    $this->post('/checkout', ['cart' => 'ORDER-77'])->assertRedirect();

    $fake->assertCreated('paymob', fn ($request) => $request->reference === 'ORDER-77');
});
```

البديل بيرفض يقرأ الـ webhooks بالقصد: الدرايفر الحقيقي بس هو اللي يقدر يتحقق من توقيع حقيقي. اختبر معالجة الـ webhooks عندك بإرسال fixture مسجّل على راوت الـ webhook، زي ما بيعمل `tests/Feature/WebhookTest.php`.

### اختبارات الباكدج نفسه

```bash
composer test        # Pest
composer analyse     # Larastan level 8 على src
composer format      # Pint
composer check       # التلاتة مع بعض
```

الاختبارات بتشتغل من غير إنترنت: الـ HTTP متزيّف والـ callbacks تسجيلات. اختبار الـ HMAC مثبّت النص المتجمّع والـ digest، فأي تغيير في ترتيب الحقول أو صياغة الـ boolean بيفشل فورًا. وGitHub Actions بيشغّل نفس التلات تشيكات على PHP 8.2 و8.3 و8.4.

وفي `tests/Feature/JourneyTest.php` بنروح أبعد: الاختبار بيشغّل `mock/gateway.php` على بورت 8137 وبيعدّي البوابات الأربعة من أول لآخر. بيعمل عملية دفع، وبيدفعها من صفحة الدفع بتاعة الـ mock، وبياخد الـ callback اللي البوابة فعلاً هتبعته (بالتوقيع بتاعه)، وبيبعتُه على راوت الـ webhook، وبيتأكد من الحدث، وبيعمل استرداد لو البوابة بتدعمها. تقدر تشغّل الـ mock بإيدك بـ `php -S 127.0.0.1:8099 mock/gateway.php` وتفتح http://127.0.0.1:8099/، والهيدر بتاعه فيه قيم الـ env اللي بتوجّه كل driver ليه. ده أداة اختبار مش بوابة: مفيش حساب ولا فلوس حقيقية.

و[sandboxes.md](sandboxes.md) بتسجّل اللي كل بوابة بتنشره عن حسابات الاختبار وهوستات التست وبيانات الكروت، وبتقول بصراحة إيه اللي لسه مش متأكد منه. ولو حاجة ماشتغلتش، [docs/ar/troubleshooting.md](troubleshooting.md) فيها المشاكل اللي الباكدج واجهها فعلاً وإيه اللي حلّ كل واحدة.

و`tests/Feature/SecurityAttackTest.php` هو الهجوم نفسه: callbacks مزوّرة ومكررة، مبالغ متلاعب فيها، payloads من بوابة على راوت بوابة تانية، روابط عدائية، سباقات idempotency، صلاحيات اللوحة، والملفات المرفوعة. موديل التهديد اللي شغّال عليه في [threat-model.md](threat-model.md)، واللي لقاه واللي صمد والمخاطر الباقية في [security-audit.md](security-audit.md). شغّله بـ `vendor/bin/pest --filter=SecurityAttackTest`. وجدول انتقالات الحالة في [state-transitions.md](state-transitions.md): كل حالة ممكن تعدي بيها الدفعة في كل بوابة، وإيه اللي بيحصل مع الـ callbacks المتأخرة والمكررة ومقلوبة الترتيب والمتناقضة.

## الترخيص

MIT. شوف [LICENSE.md](../../LICENSE.md).
