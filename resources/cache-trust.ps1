# Windows account storage proof. This script is installed with BracketSmith,
# not loaded from the consumer project. All path arguments are literal data.
param(
    [Parameter(Mandatory=$true)][string] $Path,
    [Parameter(Mandatory=$true)][string] $Base,
    [Parameter(Mandatory=$true)][ValidateSet('directory','create','file')][string] $Operation
)
$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
try {
    $sid = [Security.Principal.WindowsIdentity]::GetCurrent().User.Value
    $trusted = @($sid, 'S-1-5-18', 'S-1-5-32-544')
    $target = [IO.Path]::GetFullPath($Path)
    $basePath = [IO.Path]::GetFullPath($Base).TrimEnd('\')
    if ($target -notmatch '^[A-Za-z]:\\' -or $target.StartsWith('\\')) { throw 'Path' }
    $volume = [IO.Path]::GetPathRoot($target)
    $drive = New-Object IO.DriveInfo($volume)
    if ($drive.DriveType -ne [IO.DriveType]::Fixed -or $drive.DriveFormat -ne 'NTFS') { throw 'Volume' }

    function Assert-SafeItem([string] $Literal, [bool] $Private, [bool] $File) {
        $item = Get-Item -LiteralPath $Literal -Force
        if (($item.Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0 -or
            $item.PSIsContainer -eq $File -or
            -not [string]::Equals($item.FullName.TrimEnd('\'), $Literal.TrimEnd('\'), [StringComparison]::OrdinalIgnoreCase)) {
            throw 'Identity'
        }
        $acl = Get-Acl -LiteralPath $Literal
        $owner = $acl.GetOwner([Security.Principal.SecurityIdentifier]).Value
        if ($Private -and $trusted -notcontains $owner) { throw 'Owner' }
        if (-not $Private -and $trusted -notcontains $owner -and $owner -ne 'S-1-5-80-956008885-3418522649-1831038044-1853292631-2271478464') { throw 'Owner' }
        $danger = [Security.AccessControl.FileSystemRights]::Delete -bor [Security.AccessControl.FileSystemRights]::DeleteSubdirectoriesAndFiles -bor [Security.AccessControl.FileSystemRights]::ChangePermissions -bor [Security.AccessControl.FileSystemRights]::TakeOwnership -bor [Security.AccessControl.FileSystemRights]::WriteAttributes -bor [Security.AccessControl.FileSystemRights]::WriteExtendedAttributes
        foreach ($ace in $acl.GetAccessRules($true, $true, [Security.Principal.SecurityIdentifier])) {
            if ($ace.PropagationFlags -band [Security.AccessControl.PropagationFlags]::InheritOnly) { continue }
            if ($ace.AccessControlType -eq [Security.AccessControl.AccessControlType]::Allow -and $trusted -notcontains $ace.IdentityReference.Value) {
                if ($Private -or ($ace.FileSystemRights -band $danger)) { throw 'ACL' }
            }
        }
        if ($File) {
            $fsutil = Join-Path ([Environment]::GetFolderPath('System')) 'fsutil.exe'
            $links = @(& $fsutil hardlink list $Literal 2>$null)
            if ($LASTEXITCODE -ne 0 -or $links.Count -ne 1 -or $links[0] -notmatch '^\\') { throw 'Links' }
        }
    }

    $current = $volume
    Assert-SafeItem $current $false $false
    $components = $target.Substring($volume.Length).Split('\', [StringSplitOptions]::RemoveEmptyEntries)
    for ($i = 0; $i -lt $components.Count; $i++) {
        $parent = $current
        $current = [IO.Path]::Combine($current, $components[$i])
        $private = $current.StartsWith($basePath + '\', [StringComparison]::OrdinalIgnoreCase)
        $file = $Operation -eq 'file' -and $i -eq ($components.Count - 1)
        # Get-Item detects dangling reparse entries, unlike Test-Path alone.
        $item = Get-Item -LiteralPath $current -Force -ErrorAction SilentlyContinue
        if ($null -eq $item) {
            if ($Operation -ne 'create') { Write-Output 'absent'; exit 0 }
            # Only create beneath a parent owned and writable solely by this account
            # (plus SYSTEM/Administrators); never set ACLs on preexisting directories.
            Assert-SafeItem $parent $true $false
            [IO.Directory]::CreateDirectory($current) | Out-Null
        }
        Assert-SafeItem $current $private $file
    }
    Write-Output 'safe'
} catch {
    Write-Output 'unsafe'
    exit 1
}
