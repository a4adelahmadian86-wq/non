@extends('layouts.admin')
@section('admin-content')
<section class="store-page" dir="rtl">
  <div class="store-container" style="max-width:900px">
    <div class="store-section-head">
      <div><span class="eyebrow">فضای مدرس</span><h1>ایجاد پیش‌نویس دوره</h1><p>ایجاد دوره به معنی انتشار یا فعال‌شدن فروش آن نیست؛ انتشار پس از بررسی و تأیید مدیریت مجاز FARAST انجام می‌شود.</p></div>
      <a class="store-outline-btn" href="{{ route('instructor.courses.index') }}">بازگشت به دوره‌های من</a>
    </div>
    @if($errors->any())<div class="store-alert error" role="alert">{{ $errors->first() }}</div>@endif
    <form method="post" action="{{ route('instructor.courses.store') }}" class="store-panel" style="display:grid;gap:16px">
      @csrf
      <label>عنوان دوره
        <input name="title" value="{{ old('title') }}" maxlength="220" required>
      </label>
      <label>دسته‌بندی
        <select name="category_id" required>
          <option value="">انتخاب دسته‌بندی فعال</option>
          @foreach($categories as $category)
            <option value="{{ $category->id }}" @selected((string) old('category_id') === (string) $category->id)>{{ $category->name }}</option>
          @endforeach
        </select>
      </label>
      <label>زیرعنوان
        <input name="subtitle" value="{{ old('subtitle') }}" maxlength="220">
      </label>
      <label>معرفی کوتاه
        <textarea name="short_description" rows="2" maxlength="2000">{{ old('short_description') }}</textarea>
      </label>
      <label>توضیحات اولیه
        <textarea name="description" rows="5" maxlength="30000">{{ old('description') }}</textarea>
      </label>
      <div class="course-fields">
        <label>سطح دوره
          <select name="level" required>
            <option value="beginner" @selected(old('level', 'beginner') === 'beginner')>مقدماتی</option>
            <option value="intermediate" @selected(old('level') === 'intermediate')>متوسط</option>
            <option value="advanced" @selected(old('level') === 'advanced')>پیشرفته</option>
            <option value="all" @selected(old('level') === 'all')>همه سطوح</option>
          </select>
        </label>
        <label>زبان
          <select name="language" required>
            <option value="fa" @selected(old('language', 'fa') === 'fa')>فارسی</option>
            <option value="en" @selected(old('language') === 'en')>انگلیسی</option>
            <option value="ar" @selected(old('language') === 'ar')>عربی</option>
          </select>
        </label>
      </div>
      <p class="store-alert">این فرم فقط پیش‌نویس می‌سازد. قیمت‌گذاری، تخفیف و انتشار در اختیار مدیریت مجاز باقی می‌ماند تا سیاست‌های مربوطه در سطح محصول اعمال شوند.</p>
      <button class="store-primary-btn" type="submit">ایجاد پیش‌نویس و ورود به مدیریت محتوا</button>
    </form>
  </div>
</section>
@endsection
