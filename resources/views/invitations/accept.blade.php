<x-guest-layout>
    <form method="POST" action="{{ $acceptUrl }}">
        @csrf

        @if (! $membership->user->name)
            <div>
                <x-input-label for="name" :value="__('Ваше имя')" />
                <x-text-input id="name" name="name" class="block mt-1 w-full" :value="old('name')" required autofocus autocomplete="name" />
                <x-input-error :messages="$errors->get('name')" class="mt-2" />
            </div>
        @endif

        @if (! $membership->user->email)
            <div class="mt-4">
                <x-input-label for="email" :value="__('Email')" />
                <x-text-input id="email" name="email" type="email" class="block mt-1 w-full" :value="old('email')" required autocomplete="username" />
                <x-input-error :messages="$errors->get('email')" class="mt-2" />
            </div>
        @endif

        <div class="mt-4">
            <x-input-label for="password" :value="__('Придумайте пароль')" />
            <x-text-input id="password" name="password" type="password" class="block mt-1 w-full" required autocomplete="new-password" />
            <x-input-error :messages="$errors->get('password')" class="mt-2" />
        </div>

        <div class="mt-4">
            <x-input-label for="password_confirmation" :value="__('Повторите пароль')" />
            <x-text-input id="password_confirmation" name="password_confirmation" type="password" class="block mt-1 w-full" required autocomplete="new-password" />
            <x-input-error :messages="$errors->get('password_confirmation')" class="mt-2" />
        </div>

        <div class="flex items-center justify-end mt-4">
            <x-primary-button>{{ __('Принять приглашение') }}</x-primary-button>
        </div>
    </form>
</x-guest-layout>
