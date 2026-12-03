<x-admin.layout title="Create customer - Admin" active="admin.customers.index">
  <div class="p-4">
    <a href="{{ route('admin.customers.index') }}" class="text-xs font-semibold text-green-600 hover:underline">← Back to customers</a>
    <h1 class="mt-2 text-2xl font-bold text-text-primary">Create customer</h1>
    <p class="mt-1 text-sm text-text-subtle opacity-70">Creates a new account with owner login, plan, and validity.</p>
  </div>

  <form method="POST" action="{{ route('admin.customers.store') }}" class="mx-4 mb-8 max-w-2xl rounded-[20px] border border-border bg-elevated p-5">
    @csrf

    @if ($errors->any())
      <div class="mb-4 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-600">{{ $errors->first() }}</div>
    @endif

    <div class="grid gap-4 sm:grid-cols-2">
      <label class="flex flex-col gap-1.5 text-sm sm:col-span-2">
        <span class="font-semibold">Company / business name <span class="text-red-500">*</span></span>
        <input name="company_name" value="{{ old('company_name') }}" required maxlength="191" class="rounded-lg border border-border px-3 py-2" placeholder="Acme Pvt Ltd">
      </label>

      <label class="flex flex-col gap-1.5 text-sm sm:col-span-2">
        <span class="font-semibold">Owner full name <span class="text-red-500">*</span></span>
        <input name="owner_name" value="{{ old('owner_name') }}" required maxlength="191" class="rounded-lg border border-border px-3 py-2" placeholder="Rahul Sharma">
      </label>

      <label class="flex flex-col gap-1.5 text-sm">
        <span class="font-semibold">Login email <span class="text-red-500">*</span></span>
        <input type="email" name="email" value="{{ old('email') }}" required maxlength="191" class="rounded-lg border border-border px-3 py-2" placeholder="owner@company.com">
      </label>

      <label class="flex flex-col gap-1.5 text-sm">
        <span class="font-semibold">Phone <span class="text-red-500">*</span></span>
        <input name="phone" value="{{ old('phone') }}" required maxlength="32" class="rounded-lg border border-border px-3 py-2" placeholder="9198XXXXXXXX">
      </label>

      <label class="flex flex-col gap-1.5 text-sm sm:col-span-2">
        <span class="font-semibold">Temporary password <span class="text-red-500">*</span></span>
        <input type="text" name="password" value="{{ old('password') }}" required minlength="8" maxlength="100" class="rounded-lg border border-border px-3 py-2" placeholder="Min 8 characters" autocomplete="new-password">
        <span class="text-xs text-text-subtle">Share this with the customer. They can change it after login.</span>
      </label>

      <label class="flex flex-col gap-1.5 text-sm">
        <span class="font-semibold">Plan <span class="text-red-500">*</span></span>
        <select name="plan" required class="rounded-lg border border-border px-3 py-2">
          <option value="">Select plan</option>
          @foreach ($plans as $plan)
            <option value="{{ $plan->uuid }}" @selected(old('plan') === $plan->uuid)>
              {{ $plan->name }}
              @if ($plan->price !== null)
                ({{ $plan->currency ?? 'INR' }} {{ number_format((float) $plan->price, 2) }})
              @endif
            </option>
          @endforeach
        </select>
      </label>

      <label class="flex flex-col gap-1.5 text-sm">
        <span class="font-semibold">Validity days (optional)</span>
        <input type="number" name="validity_days" value="{{ old('validity_days') }}" min="1" max="3650" class="rounded-lg border border-border px-3 py-2" placeholder="Uses plan default if blank">
      </label>

      <label class="flex flex-col gap-1.5 text-sm">
        <span class="font-semibold">Timezone</span>
        <input name="timezone" value="{{ old('timezone', 'Asia/Kolkata') }}" maxlength="64" class="rounded-lg border border-border px-3 py-2">
      </label>

      <label class="flex flex-col gap-1.5 text-sm">
        <span class="font-semibold">Country code</span>
        <input name="country_code" value="{{ old('country_code', 'IN') }}" maxlength="2" class="rounded-lg border border-border px-3 py-2" placeholder="IN">
      </label>
    </div>

    <div class="mt-6 flex gap-3">
      <button type="submit" class="rounded-lg bg-green-500 px-4 py-2 text-sm font-semibold text-white hover:bg-green-600">Create customer</button>
      <a href="{{ route('admin.customers.index') }}" class="rounded-lg border border-border px-4 py-2 text-sm font-semibold">Cancel</a>
    </div>
  </form>
</x-admin.layout>
