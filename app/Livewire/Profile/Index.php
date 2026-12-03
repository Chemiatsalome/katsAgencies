<?php

namespace App\Livewire\Profile;

use Illuminate\Support\Facades\Auth;
use Livewire\Component;

/**
 * The one account-settings page every role lands on (name/password/delete —
 * see livewire/profile/*-form.blade.php). It used to render on the generic
 * Breeze layout with no sidebar, which left whoever landed here (often a
 * freshly invited manager/tenant asked to confirm their address) with no
 * obvious way back into the app. Layout is picked per role so everyone gets
 * their normal chrome back instead of a dead end.
 */
class Index extends Component
{
    public function render()
    {
        $layout = Auth::user()->hasRole('tenant') ? 'layouts.tenant' : 'layouts.admin';

        return view('livewire.profile.index')->layout($layout);
    }
}
