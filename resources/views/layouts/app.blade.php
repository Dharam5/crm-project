<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>@yield('title', 'Digilytixs CRM') — AUTOLEADS PRO</title>
<script src="https://cdn.tailwindcss.com/3.4.17"></script>
<script src="https://unpkg.com/alpinejs@3.14.0/dist/cdn.min.js" defer></script>
<style>
  body { font-family: Inter, ui-sans-serif, system-ui, sans-serif; background: #f1f5f9; }
  .nav-active { background: #1e3a8a; color: #fff; }
  .nav-item:hover { background: #1e293b; }
  ::-webkit-scrollbar { width: 5px; height: 5px; }
  ::-webkit-scrollbar-track { background: #f1f5f9; }
  ::-webkit-scrollbar-thumb { background: #94a3b8; border-radius: 999px; }
</style>
</head>
<body class="text-slate-800 antialiased" x-data="{ sidebarOpen: false }">

<div class="min-h-screen flex">

    {{-- ── Sidebar ────────────────────────────────────────────── --}}
    <aside
        class="w-64 bg-slate-950 text-slate-200 flex flex-col fixed inset-y-0 left-0 z-30 transition-transform duration-200
               md:static md:translate-x-0"
        :class="sidebarOpen ? 'translate-x-0' : '-translate-x-full md:translate-x-0'"
    >
        <div class="px-5 py-5 border-b border-slate-800">
            <div class="text-lg font-bold text-white leading-tight">
                DIGILYTIXS <span class="text-blue-400">CRM</span>
            </div>
            <div class="text-xs text-slate-500 mt-0.5">AUTOLEADS PRO</div>
        </div>

        <nav class="flex-1 px-3 py-4 space-y-0.5 overflow-y-auto">
            @if(auth()->user()->is_super_admin)
                <div class="pt-2 pb-1">
                    <div class="text-xs text-slate-500 uppercase tracking-wider px-3 mb-2">Platform Administration</div>
                </div>
                <a href="{{ route('admin.dashboard') }}"
                   class="nav-item flex items-center gap-2.5 rounded-lg px-3 py-2 text-sm transition
                          {{ request()->is('admin') || request()->is('admin/analytics*') ? 'nav-active' : 'text-slate-300 hover:text-white' }}">
                    <span>🏠</span> Platform Overview
                </a>
                <a href="{{ route('admin.organizations') }}"
                   class="nav-item flex items-center gap-2.5 rounded-lg px-3 py-2 text-sm transition
                          {{ request()->is('admin/organizations*') ? 'nav-active' : 'text-slate-300 hover:text-white' }}">
                    <span>🏢</span> Organizations
                </a>
                <a href="{{ route('admin.analytics') }}"
                   class="nav-item flex items-center gap-2.5 rounded-lg px-3 py-2 text-sm transition
                          {{ request()->is('admin/analytics*') ? 'nav-active' : 'text-slate-300 hover:text-white' }}">
                    <span>📊</span> Platform Analytics
                </a>
                <a href="{{ route('admin.packages') }}"
                   class="nav-item flex items-center gap-2.5 rounded-lg px-3 py-2 text-sm transition
                          {{ request()->is('admin/packages*') ? 'nav-active' : 'text-slate-300 hover:text-white' }}">
                    <span>💳</span> Package Management
                </a>
                <a href="{{ route('admin.integrations') }}"
                   class="nav-item flex items-center gap-2.5 rounded-lg px-3 py-2 text-sm transition
                          {{ request()->is('admin/integrations*') ? 'nav-active' : 'text-slate-300 hover:text-white' }}">
                    <span>🔌</span> Integrations & Readiness
                </a>
                <a href="{{ route('admin.no-show-recoveries') }}"
                   class="nav-item flex items-center gap-2.5 rounded-lg px-3 py-2 text-sm transition
                          {{ request()->is('admin/no-show-recoveries*') ? 'nav-active' : 'text-slate-300 hover:text-white' }}">
                    <span>🧾</span> No Show Recovery Review
                </a>
            @else

            @php
            $nav = [
                ['dashboard',    'Dashboard',           '/dashboard',   '🏠'],
                ['leads.index',  'Leads',               '/leads',       '👥'],
                ['pipeline',     'Pipeline',            '/pipeline',    '📋'],
            ];
            @endphp
            @foreach($nav as [$name, $label, $path, $icon])
            <a href="{{ url($path) }}"
               class="nav-item flex items-center gap-2.5 rounded-lg px-3 py-2 text-sm transition
                      {{ request()->is(trim($path,'/').'*') ? 'nav-active' : 'text-slate-300 hover:text-white' }}">
                <span>{{ $icon }}</span> {{ $label }}
            </a>
            @endforeach

            @if(auth()->user()->role==='owner'||auth()->user()->role==='admin'||in_array('whatsapp.view',auth()->user()->permissions??[]))
            <a href="{{ route('whatsapp.index') }}"
               class="nav-item flex items-center gap-2.5 rounded-lg px-3 py-2 text-sm transition
                      {{ request()->is('whatsapp*') ? 'nav-active' : 'text-slate-300 hover:text-white' }}">
                <span>💬</span> WhatsApp Inbox
            </a>
            @endif

            @if(auth()->user()->role==='owner'||auth()->user()->role==='admin'||in_array('calls.view',auth()->user()->permissions??[]))
            <a href="{{ route('calls.index') }}"
               class="nav-item flex items-center gap-2.5 rounded-lg px-3 py-2 text-sm transition
                      {{ request()->is('calls*') ? 'nav-active' : 'text-slate-300 hover:text-white' }}">
                <span>📞</span> Call History
            </a>
            @endif

            @if(auth()->user()->role==='owner'||auth()->user()->role==='admin'||in_array('campaigns.manage',auth()->user()->permissions??[]))
            <a href="{{ route('campaigns.index') }}"
               class="nav-item flex items-center gap-2.5 rounded-lg px-3 py-2 text-sm transition
                      {{ request()->is('campaigns*') ? 'nav-active' : 'text-slate-300 hover:text-white' }}">
                <span>🎯</span> Campaigns
            </a>
            @endif

            @if(auth()->user()->role==='owner'||auth()->user()->role==='admin'||in_array('reminders.view',auth()->user()->permissions??[]))
            <a href="{{ route('reminders') }}"
               class="nav-item flex items-center gap-2.5 rounded-lg px-3 py-2 text-sm transition
                      {{ request()->is('reminders*') ? 'nav-active' : 'text-slate-300 hover:text-white' }}">
                <span>🔔</span> Follow-up Reminders
            </a>
            @endif

            @if(auth()->user()->role==='owner'||auth()->user()->role==='admin')
            <a href="{{ route('team.index') }}"
               class="nav-item flex items-center gap-2.5 rounded-lg px-3 py-2 text-sm transition
                      {{ request()->is('team*') ? 'nav-active' : 'text-slate-300 hover:text-white' }}">
                <span>👤</span> Team
            </a>
            @endif

            @if(auth()->user()->role==='owner'||auth()->user()->role==='admin'||in_array('analytics.view',auth()->user()->permissions??[]))
            <a href="{{ route('analytics') }}"
               class="nav-item flex items-center gap-2.5 rounded-lg px-3 py-2 text-sm transition
                      {{ request()->is('analytics*') ? 'nav-active' : 'text-slate-300 hover:text-white' }}">
                <span>📊</span> Analytics
            </a>
            @endif

            {{-- AUTOLEADS PRO Centers --}}
            <div class="pt-3 pb-1">
                <div class="text-xs text-slate-600 uppercase tracking-wider px-3 mb-1">AUTOLEADS PRO</div>
            </div>
            <a href="{{ route('centers.index', ['center' => 'overview']) }}"
               class="nav-item flex items-center gap-2.5 rounded-lg px-3 py-2 text-sm transition
                      {{ request()->is('centers*') ? 'nav-active' : 'text-slate-300 hover:text-white' }}">
                <span>⚡</span> Automation Centers
            </a>

            @if(auth()->user()->is_super_admin)
            <div class="pt-3 pb-1">
                <div class="text-xs text-slate-600 uppercase tracking-wider px-3 mb-1">Platform Admin</div>
            </div>
            <a href="{{ route('admin.organizations') }}"
               class="nav-item flex items-center gap-2.5 rounded-lg px-3 py-2 text-sm transition text-slate-300 hover:text-white">
                <span>🏢</span> Organizations
            </a>
            @endif

            <a href="{{ route('settings') }}"
               class="nav-item flex items-center gap-2.5 rounded-lg px-3 py-2 text-sm transition
                      {{ request()->is('settings*') ? 'nav-active' : 'text-slate-300 hover:text-white' }}">
                <span>⚙️</span> Settings & Integrations
            </a>
        
            @endif
</nav>

        <div class="px-5 py-4 border-t border-slate-800">
            <div class="text-xs text-slate-600">
                {{ auth()->user()->organization?->name ?? 'Platform' }}<br>
                <span class="capitalize">{{ auth()->user()->role }}</span>
            </div>
        </div>
    </aside>

    {{-- ── Main ─────────────────────────────────────────────────── --}}
    <div class="flex-1 min-w-0 flex flex-col">

        {{-- Top header --}}
        <header class="bg-white border-b px-4 md:px-6 py-3 flex justify-between items-center sticky top-0 z-20">
            <div class="flex items-center gap-3">
                {{-- Mobile hamburger --}}
                <button class="md:hidden p-1 rounded" @click="sidebarOpen = !sidebarOpen">
                    <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"/>
                    </svg>
                </button>
                <div class="font-semibold text-sm">@yield('heading', 'Workspace')</div>
            </div>
            <div class="flex items-center gap-4 text-sm">
                <a href="{{ route('profile.edit') }}"
                   class="flex items-center gap-2 rounded-lg px-2 py-1.5 transition hover:bg-slate-100 {{ request()->routeIs('profile.*') ? 'bg-blue-50 ring-1 ring-blue-200' : '' }}"
                   title="Manage your profile">

                    @if(auth()->user()->profile_photo_path)
                        <img
                            src="{{ asset('storage/' . auth()->user()->profile_photo_path) }}"
                            alt="Profile"
                            class="w-9 h-9 rounded-full object-cover border border-slate-200"
                        >
                    @else
                        <span class="w-9 h-9 rounded-full bg-blue-100 text-blue-700 flex items-center justify-center font-bold">
                            {{ strtoupper(substr(auth()->user()->name ?: 'U', 0, 1)) }}
                        </span>
                    @endif

                    <span class="text-slate-700 font-medium hidden sm:block">
                        {{ auth()->user()->name }}
                        <span class="block text-xs text-slate-500 font-normal">{{ auth()->user()->email }}</span>
                    </span>
                </a>

                <form method="post" action="{{ route('logout') }}">
                    @csrf
                    <button class="text-blue-700 hover:text-blue-900 font-medium">Sign out</button>
                </form>
            </div>
        </header>

        {{-- Page content --}}
        <main class="flex-1 min-w-0 p-4 md:p-6 w-full {{ auth()->user()->is_super_admin ? 'max-w-none' : 'max-w-7xl mx-auto' }}">
            @if(session('success'))
            <div class="mb-4 rounded-lg bg-green-50 border border-green-200 text-green-800 px-4 py-3 text-sm flex justify-between">
                <span>{{ session('success') }}</span>
                <button onclick="this.parentElement.remove()">✕</button>
            </div>
            @endif

            @if($errors->any())
            <div class="mb-4 rounded-lg bg-red-50 border border-red-200 text-red-800 px-4 py-3 text-sm">
                @foreach($errors->all() as $error)
                <div>{{ $error }}</div>
                @endforeach
            </div>
            @endif

            @yield('content')
        </main>
    </div>

    {{-- Mobile sidebar overlay --}}
    <div class="fixed inset-0 bg-black/50 z-20 md:hidden"
         x-show="sidebarOpen"
         @click="sidebarOpen = false"
         x-transition:enter="transition ease-out duration-200"
         x-transition:leave="transition ease-in duration-150"
         style="display:none">
    </div>
</div>

@stack('scripts')
</body>
</html>
