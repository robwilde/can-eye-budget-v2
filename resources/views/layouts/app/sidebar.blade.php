<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    @include('partials.head')
</head>
<body class="min-h-screen bg-bg-page text-fg-1">
@php
    $navItem = 'text-white! hover:text-white! hover:bg-cib-teal-500! data-current:bg-cib-yellow-400! data-current:text-cib-black! data-current:border-2! data-current:border-cib-black! data-current:shadow-pop-sm!';
@endphp

<flux:sidebar sticky collapsible="mobile" class="border-e-2! border-cib-black! bg-cib-teal-450! text-white!">
    <flux:sidebar.header>
        <x-app-logo :sidebar="true" href="{{ route('dashboard') }}" wire:navigate/>
        <flux:sidebar.collapse class="lg:hidden"/>
    </flux:sidebar.header>

    <flux:sidebar.nav>
        <flux:sidebar.group :heading="__('Platform')" class="grid [&>div:first-child_div]:text-cib-teal-50">
            <flux:sidebar.item icon="home" :href="route('dashboard')" :current="request()->routeIs('dashboard')" wire:navigate :class="$navItem">
                {{ __('Dashboard') }}
            </flux:sidebar.item>
            <flux:sidebar.item icon="credit-card" :href="route('accounts')" :current="request()->routeIs('accounts')" wire:navigate :class="$navItem">
                {{ __('Accounts') }}
            </flux:sidebar.item>
            <flux:sidebar.item icon="arrows-right-left" :href="route('transactions')" :current="request()->routeIs('transactions')" wire:navigate
                               :class="$navItem">
                {{ __('Transactions') }}
            </flux:sidebar.item>
            <flux:sidebar.item icon="calendar-days" :href="route('calendar')" :current="request()->routeIs('calendar')" wire:navigate :class="$navItem">
                {{ __('Calendar') }}
            </flux:sidebar.item>
            <flux:sidebar.item icon="chart-bar" :href="route('reports')" :current="request()->routeIs('reports')" wire:navigate :class="$navItem">
                {{ __('Reports') }}
            </flux:sidebar.item>
            <flux:sidebar.item icon="banknotes" :href="route('budget')" :current="request()->routeIs('budget')" wire:navigate :class="$navItem">
                {{ __('Budget') }}
            </flux:sidebar.item>
            @if (config('budget.bills_page') && \App\Services\Recurring\RecurringGate::enabled(auth()->user()))
                <flux:sidebar.item icon="receipt-percent" :href="route('bills')" :current="request()->routeIs('bills')" wire:navigate :class="$navItem" data-testid="nav-bills">
                    {{ __('Bills') }}
                </flux:sidebar.item>
            @endif
            @if (config('budget.goals_enabled'))
                <flux:sidebar.item icon="flag" :href="route('goals')" :current="request()->routeIs('goals', 'goals.*')" wire:navigate :class="$navItem">
                    {{ __('Goals') }}
                </flux:sidebar.item>
            @endif
            @if (app(\App\Services\Assistant\AssistantAvailability::class)->chatEnabled())
                <flux:sidebar.item icon="sparkles" :href="route('assistant')" :current="request()->routeIs('assistant')" wire:navigate :class="$navItem">
                    {{ __('Assistant') }}
                </flux:sidebar.item>
            @endif
            <flux:sidebar.item icon="arrow-up-tray" :href="route('import-bank')" :current="request()->routeIs('import-bank')" wire:navigate
                               :class="$navItem">
                {{ __('Import Bank') }}
            </flux:sidebar.item>
            <flux:sidebar.item icon="document-text" :href="route('statements')" :current="request()->routeIs('statements')" wire:navigate :class="$navItem">
                {{ __('Statements') }}
            </flux:sidebar.item>
            <flux:sidebar.item icon="funnel" :href="route('rules')" :current="request()->routeIs('rules')" wire:navigate :class="$navItem">
                {{ __('Rules') }}
                <livewire:bnpl-pending-badge />
            </flux:sidebar.item>
            <flux:sidebar.item icon="tag" :href="route('tags')" :current="request()->routeIs('tags')" wire:navigate :class="$navItem">
                {{ __('Tags') }}
            </flux:sidebar.item>
            <flux:sidebar.item icon="building-storefront" :href="route('merchants')" :current="request()->routeIs('merchants')" wire:navigate :class="$navItem">
                {{ __('Merchants') }}
            </flux:sidebar.item>
            @if (config('budget.insights_enabled'))
                <flux:sidebar.item icon="light-bulb" :href="route('insights')" :current="request()->routeIs('insights')" wire:navigate :class="$navItem">
                    {{ __('Insights') }}
                </flux:sidebar.item>
            @endif
        </flux:sidebar.group>
    </flux:sidebar.nav>

    <flux:spacer/>

    @if($shellUser)
        <x-sidebar-user-menu
            :user="$shellUser"
            :account-count="$shellAccountCount"
            :synced-human="$shellSyncedHuman"
        />
    @endif
</flux:sidebar>

@include('layouts.app.partials.topbar')

@include('layouts.app.partials.mobile-tabbar')

<main data-flux-main style="grid-area: main" class="min-w-0 pb-28 lg:pb-8">
    {{ $slot }}
</main>

@if (auth()->user()?->hasVerifiedEmail())
    <livewire:feedback-widget/>
    <livewire:transaction-modal/>
@endif
<flux:toast/>

@fluxScripts
</body>
</html>
