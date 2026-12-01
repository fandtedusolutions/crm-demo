<ul class="nav nav-tabs mb-3">
    <li class="nav-item">
        <a class="nav-link {{ request()->routeIs('sales-crm.registrations.*') ? 'active' : '' }}" href="{{ route('sales-crm.registrations.index') }}">
            Registrations
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link {{ request()->routeIs('sales-crm.payments.*') ? 'active' : '' }}" href="{{ route('sales-crm.payments.index') }}">
            Payments
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link {{ request()->routeIs('sales-crm.converted-leads.*') ? 'active' : '' }}" href="{{ route('sales-crm.converted-leads.index') }}">
            Converted leads
        </a>
    </li>
</ul>
