@can('enterprise.manage')
    <div class="row g-3 mt-0">
        <div class="col-lg-8">
            @livewire('enterprise-connect.user-whitelabel', ['user' => $user], key('ec-wl-'.$user->id))
        </div>
    </div>
@endcan
