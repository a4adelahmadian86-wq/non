@extends('layouts.app')
@section('content')
<div class="farast-admin farast-admin-workspace" dir="rtl">
    @include('components.dashboard-navigation')
    <main class="farast-admin-main">
        @yield('admin-content')
    </main>
</div>
@endsection
