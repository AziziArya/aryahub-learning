// Every user-visible string lives here (Persian only). Pages import from this file, never hard-code text.
export const fa = {
  app: { name: 'آریاهاب', product: 'AryaHub Learning', skip: 'پرش به محتوا', footer: 'پلتفرم یادگیری آریاهاب' },
  nav: { home: 'خانه', logout: 'خروج', login: 'ورود', register: 'ثبت‌نام' },
  roles: { student: 'دانش‌آموز', admin: 'مدیر' },
  common: { loading: 'در حال بارگذاری…', retry: 'تلاش دوباره', back: 'بازگشت', backHome: 'بازگشت به خانه', close: 'بستن', optional: 'اختیاری', ref: 'کد پیگیری' },
  states: { offline: 'اتصال اینترنت قطع است. دوباره که وصل شوید ادامه می‌دهیم.', online: 'اتصال دوباره برقرار شد.',
    notFoundTitle: 'صفحه پیدا نشد', notFoundText: 'نشانی‌ای که باز کردید وجود ندارد یا جابه‌جا شده است.',
    forbiddenTitle: 'دسترسی ندارید', forbiddenText: 'این بخش برای حساب شما در دسترس نیست.',
    errorTitle: 'مشکلی پیش آمد', sessionTitle: 'نشست شما تمام شد', sessionText: 'برای ادامه دوباره وارد شوید. کارهایی که هنوز ذخیره نشده‌اند ممکن است از دست بروند.', sessionButton: 'ورود دوباره' },
  validation: { summary: 'لطفاً این موارد را اصلاح کنید:', required: 'این فیلد را پر کنید.', email: 'یک ایمیل معتبر وارد کنید.', passwordMin: 'رمز عبور دست‌کم ۱۰ نویسه باشد.',
    passwordMax: 'رمز عبور حداکثر ۱۲۸ نویسه باشد.', nameMax: 'نام حداکثر ۶۰ نویسه باشد.', mismatch: 'تکرار رمز عبور با رمز عبور یکی نیست.' },
  auth: {
    loginTitle: 'ورود', registerTitle: 'ثبت‌نام', forgotTitle: 'فراموشی رمز عبور', resetTitle: 'رمز عبور تازه',
    email: 'ایمیل', password: 'رمز عبور', passwordNew: 'رمز عبور تازه', passwordRepeat: 'تکرار رمز عبور', displayName: 'نام نمایشی', inviteCode: 'کد دعوت',
    passwordHint: 'دست‌کم ۱۰ نویسه.', inviteHint: 'کدی که مدیر کلاس به شما داده است.',
    loginSubmit: 'ورود', registerSubmit: 'ساخت حساب', forgotSubmit: 'ارسال پیوند بازنشانی', resetSubmit: 'ذخیره‌ی رمز عبور',
    toForgot: 'رمز عبور را فراموش کرده‌اید؟', toRegister: 'حساب ندارید؟ ثبت‌نام کنید', toLogin: 'حساب دارید؟ وارد شوید', toLoginAfterReset: 'رفتن به صفحه‌ی ورود',
    forgotDone: 'اگر حسابی با این ایمیل وجود داشته باشد، پیوند بازنشانی رمز عبور برایش ارسال شده است. صندوق ایمیل و پوشه‌ی هرزنامه را بررسی کنید.',
    resetDone: 'رمز عبور شما تغییر کرد. حالا می‌توانید وارد شوید.', resetNoToken: 'این پیوند ناقص است. دوباره درخواست بازنشانی بدهید.', toForgotAgain: 'درخواست پیوند تازه',
    busy: 'لطفاً صبر کنید…' },
  home: { hello: 'سلام،', intro: 'ورود شما موفق بود. بخش‌های یادگیری، تمرین، میز کار و جامعه در مرحله‌های بعدی ساخته می‌شوند و فعلاً در این صفحه چیزی برای انجام نیست.', role: 'نقش حساب' },
  errors: {
    NETWORK: 'ارتباط با سرور برقرار نشد. اتصال اینترنت را بررسی کنید و دوباره تلاش کنید.',
    UNAUTHENTICATED: 'برای ادامه وارد شوید.', FORBIDDEN: 'به این بخش دسترسی ندارید.', NOT_FOUND: 'مورد درخواستی پیدا نشد.',
    VALIDATION_ERROR: 'بعضی فیلدها نیاز به اصلاح دارند.', FIELD_REJECTED: 'این مقدار پذیرفته نشد.',
    INVALID_CREDENTIALS: 'ایمیل یا رمز عبور درست نیست.', TOO_MANY_ATTEMPTS: 'تلاش‌های ناموفق زیاد بود. چند دقیقه صبر کنید و دوباره امتحان کنید.',
    ACCOUNT_INACTIVE: 'این حساب فعال نیست. با مدیر تماس بگیرید.', DEVICE_REVOKED: 'این دستگاه مسدود شده است. با مدیر تماس بگیرید.',
    EMAIL_TAKEN: 'حسابی با این ایمیل وجود دارد.', WEAK_PASSWORD: 'این رمز عبور خیلی ساده است. رمز دیگری انتخاب کنید.',
    INVALID_RESET_TOKEN: 'این پیوند معتبر نیست یا منقضی شده است. دوباره درخواست بدهید.',
    RATE_LIMITED: 'درخواست‌ها زیاد بود. کمی صبر کنید و دوباره تلاش کنید.', INTERNAL: 'مشکلی در سرور پیش آمد. کمی بعد دوباره تلاش کنید.',
    GENERIC: 'کار انجام نشد. دوباره تلاش کنید.',
  },
};
// The invite code and registration-closed case both arrive as FORBIDDEN from the server; the register page words it itself.
export const faRegisterForbidden = 'کد دعوت درست نیست یا ثبت‌نام برای شما باز نیست.';
