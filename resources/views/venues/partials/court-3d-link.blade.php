<a class="button secondary app-court-3d-link" href="{{ $court3dUrl }}" @if($legacyGameLink ?? false) data-court-3d-legacy @endif>
    <svg aria-hidden="true" width="20" height="20"><use href="#ball"/></svg>
    <span>@if(!empty($court3dName)){{ $court3dName }} — @endif Играть на 3D-площадке</span>
</a>
