<table class="tbl"><thead><tr><th scope="col">{{ $head }}</th><th scope="col">Sign-in name</th><th scope="col" class="r">Code</th></tr></thead><tbody>
@foreach ($people as $u)<tr><td data-label="{{ $head }}">{{ $u['name'] }}<span class="block text-sm text-soft">{{ $u['role'] === mb_strtoupper($u['role']) ? ucfirst(strtolower($u['role'])) : $u['role'] }}</span></td><td data-label="Sign-in name"><span class="any select-all">{{ $u['login'] }}</span></td><td class="r" data-label="Code"><b class="num select-all text-lg">{{ $u['code'] }}</b></td></tr>@endforeach
</tbody></table>
