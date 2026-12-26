# Windows account storage proof. This script is installed with BracketSmith,
# not loaded from the consumer project. All path arguments are literal data.
param(
    [Parameter(Mandatory=$true)][string] $Path,
    [Parameter(Mandatory=$true)][string] $Base,
    [Parameter(Mandatory=$true)][string] $Project,
    [Parameter(Mandatory=$true)][ValidateSet('directory','create','file')][string] $Operation,
    [switch] $Diagnostic
)
$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
try {
    # Win32 handle metadata does not require admin rights or fsutil.
    Add-Type -TypeDefinition @'
using System;
using System.ComponentModel;
using System.Runtime.InteropServices;
using System.Text;
using Microsoft.Win32.SafeHandles;
public static class BracketSmithNative {
    [StructLayout(LayoutKind.Sequential)]
    private struct Info {
        public uint Attributes;
        public System.Runtime.InteropServices.ComTypes.FILETIME Creation;
        public System.Runtime.InteropServices.ComTypes.FILETIME Access;
        public System.Runtime.InteropServices.ComTypes.FILETIME Write;
        public uint Volume, SizeHigh, SizeLow, Links, IndexHigh, IndexLow;
    }
    [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    private static extern SafeFileHandle CreateFile(string name, uint access, uint share,
        IntPtr security, uint create, uint flags, IntPtr template);
    [DllImport("kernel32.dll", SetLastError = true)]
    private static extern bool GetFileInformationByHandle(SafeFileHandle handle, out Info info);
    [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    private static extern uint GetFinalPathNameByHandle(SafeFileHandle handle, StringBuilder path, uint length, uint flags);
    public static string Inspect(string name, bool file) {
        using (var h = CreateFile(name, 0, 7, IntPtr.Zero, 3, 0x02200000, IntPtr.Zero)) {
            if (h.IsInvalid) throw new Win32Exception(Marshal.GetLastWin32Error());
            Info info;
            if (!GetFileInformationByHandle(h, out info)) throw new Win32Exception(Marshal.GetLastWin32Error());
            if ((info.Attributes & 0x400) != 0 || (((info.Attributes & 0x10) == 0) != file) ||
                (file && info.Links != 1)) throw new InvalidOperationException("Identity");
            var path = new StringBuilder(32768);
            uint count = GetFinalPathNameByHandle(h, path, (uint)path.Capacity, 0);
            if (count == 0 || count >= path.Capacity) throw new Win32Exception(Marshal.GetLastWin32Error());
            string value = path.ToString();
            if (!value.StartsWith(@"\\?\") || value.Length < 7 || value[5] != ':') throw new InvalidOperationException("Identity");
            return value.Substring(4);
        }
    }
}
'@
    $sid = [Security.Principal.WindowsIdentity]::GetCurrent().User.Value
    $trusted = @($sid, 'S-1-5-18', 'S-1-5-32-544')
    $target = [IO.Path]::GetFullPath($Path)
    $basePath = [IO.Path]::GetFullPath($Base).TrimEnd('\')
    if ($target -notmatch '^[A-Za-z]:\\' -or $target.StartsWith('\\')) { throw 'Path' }
    $projectRoot = [BracketSmithNative]::Inspect([IO.Path]::GetFullPath($Project), $false).TrimEnd('\')
    if ($target.Equals($projectRoot, [StringComparison]::OrdinalIgnoreCase) -or
        $target.StartsWith($projectRoot + '\', [StringComparison]::OrdinalIgnoreCase)) { throw 'Project' }
    $volume = [IO.Path]::GetPathRoot($target)
    $drive = [IO.DriveInfo]::new($volume)
    if ($drive.DriveType -ne [IO.DriveType]::Fixed -or $drive.DriveFormat -ne 'NTFS') { throw 'Volume' }

    function Assert-SafeItem([string] $Literal, [bool] $Private, [bool] $File) {
        $resolved = [BracketSmithNative]::Inspect($Literal, $File)
        if (-not [string]::Equals($resolved.TrimEnd('\'), $Literal.TrimEnd('\'), [StringComparison]::OrdinalIgnoreCase)) {
            throw 'Identity'
        }
        # Use the .NET Framework API directly: pwsh hosts can expose a module
        # search path that is incompatible with Windows PowerShell's Get-Acl.
        $sections = [Security.AccessControl.AccessControlSections]::Owner -bor [Security.AccessControl.AccessControlSections]::Access
        if ($File) { $acl = [IO.File]::GetAccessControl($Literal, $sections) }
        else { $acl = [IO.Directory]::GetAccessControl($Literal, $sections) }
        $descriptor = [Security.AccessControl.RawSecurityDescriptor]::new($acl.GetSecurityDescriptorBinaryForm(), 0)
        if ($null -eq $descriptor.DiscretionaryAcl) { throw 'ACL' }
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
        $item = $null
        try { $item = Get-Item -LiteralPath $current -Force -ErrorAction Stop }
        catch [System.Management.Automation.ItemNotFoundException] { }
        catch { throw 'Lookup' }
        if ($null -eq $item) {
            if ($Operation -ne 'create') { Write-Output 'absent'; exit 0 }
            # Only create beneath a parent owned and writable solely by this account
            # (plus SYSTEM/Administrators); never set ACLs on preexisting directories.
            Assert-SafeItem $parent $true $false
            $security = [Security.AccessControl.DirectorySecurity]::new()
            $security.SetAccessRuleProtection($true, $false)
            $security.SetOwner(([Security.Principal.SecurityIdentifier]::new($sid)))
            foreach ($id in $trusted) {
                $rule = [Security.AccessControl.FileSystemAccessRule]::new(
                    ([Security.Principal.SecurityIdentifier]::new($id)),
                    [Security.AccessControl.FileSystemRights]::FullControl,
                    ([Security.AccessControl.InheritanceFlags]::ContainerInherit -bor [Security.AccessControl.InheritanceFlags]::ObjectInherit),
                    [Security.AccessControl.PropagationFlags]::None,
                    [Security.AccessControl.AccessControlType]::Allow)
                $security.AddAccessRule($rule)
            }
            [IO.Directory]::CreateDirectory($current, $security) | Out-Null
        }
        Assert-SafeItem $current $private $file
    }
    Write-Output 'safe'
} catch {
    if ($Diagnostic) {
        # Only the integration harness invokes this against its own synthetic fixture.
        Write-Output ('fixture-exception: ' + $_.Exception.GetType().FullName + ': ' + $_.Exception.Message)
        Write-Output ('fixture-line: ' + $_.InvocationInfo.ScriptLineNumber)
    }
    $reason = $_.Exception.Message
    if ($reason -notin @('Path','Volume','Identity','Owner','ACL','Lookup','Project')) { $reason = 'Native' }
    Write-Output ('unsafe:' + $reason)
    exit 1
}
