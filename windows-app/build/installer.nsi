# The installer: for one person, without administrator rights, with one box to tick and one button to press.
# build/Dockerfile runs it. It needs /DVERSION=1.0.0.
#
# It uses none of NSIS's plug-ins (nsExec, System and what the headers do with them): an installer carries those as DLLs
# without a signature, and the Microsoft Store wants every program in an installer signed. The Dockerfile deletes them,
# so a line that needs one stops the build.

Unicode true
SetCompressor /SOLID lzma
# Leave out the files' dates, which change with every build, so that the same source gives the same installer.
SetDateSave off
ManifestDPIAware true
RequestExecutionLevel user

!include "MUI2.nsh"
!include "WinVer.nsh"

# The names the app uses for its files and its entries in the registry, see cmd/sc-killboard/main.go.
!define NAME "SC Killboard"
!define PUBLISHER "ENIGM4" # as in the Microsoft Store, which wants another name here than the app's
!define EXE "${NAME}.exe"
!define RUN_VALUE "SC-Killboard"
!define UNINSTALL_KEY "Software\Microsoft\Windows\CurrentVersion\Uninstall\${NAME}"
!define RUN_KEY "Software\Microsoft\Windows\CurrentVersion\Run"
!define NOTIFICATIONS_KEY "Software\Classes\AppUserModelId\${NAME}"
!define WEBVIEW "Microsoft\EdgeUpdate\Clients\{F3017226-FE2A-4295-8BDF-00C3A9A7E4C5}"

Name "${NAME}"
OutFile "SC-Killboard-Setup-${VERSION}.exe"
InstallDir "$LOCALAPPDATA\Programs\${NAME}"
BrandingText " "
ShowInstDetails nevershow
ShowUninstDetails nevershow
AutoCloseWindow true # the app opens, which says more than a last page

# The uninstaller is a program of its own, and a release signs it like the app (the Microsoft Store wants every program
# in an installer signed). So the build makes it twice. With UNINSTALLER_OUT, makensis copies the uninstaller it has just
# made to that file, and the installer it makes is not kept: a release signs that file. Without it, makensis replaces the
# uninstaller it has just made with uninstall.exe from the files it packs, signed or not: the two are the same bytes
# before signing, since the same source gives the same files.
!ifdef UNINSTALLER_OUT
    !uninstfinalize 'cp "%1" "${UNINSTALLER_OUT}"'
!else
    !uninstfinalize 'cp "uninstall.exe" "%1"'
!endif

VIProductVersion "${VERSION}.0"
VIAddVersionKey "ProductName" "${NAME}"
VIAddVersionKey "FileDescription" "${NAME} Setup"
VIAddVersionKey "ProductVersion" "${VERSION}"
VIAddVersionKey "FileVersion" "${VERSION}"
VIAddVersionKey "LegalCopyright" ""

!define MUI_ICON "app.ico"
!define MUI_UNICON "app.ico"

# Every text is in frontend/src/texts, for all languages; build/resources makes texts.nsh of them, below.
!define MUI_PAGE_HEADER_TEXT "$(title)"
!define MUI_PAGE_HEADER_SUBTEXT "$(subtitle)"
!define MUI_LICENSEPAGE_TEXT_TOP "$(about)"
!define MUI_LICENSEPAGE_TEXT_BOTTOM "$(press)"
!define MUI_LICENSEPAGE_BUTTON "$(button)"
# The person agrees to the terms of use here. Until the box is ticked, Install cannot be pressed.
!define MUI_LICENSEPAGE_CHECKBOX
!define MUI_LICENSEPAGE_CHECKBOX_TEXT "$(agree)"
!insertmacro MUI_PAGE_LICENSE "$(notice)"
!insertmacro MUI_PAGE_INSTFILES

!define MUI_UNCONFIRMPAGE_TEXT_TOP "$(uninstall)"
!insertmacro MUI_UNPAGE_CONFIRM
!insertmacro MUI_UNPAGE_INSTFILES

# The languages come after the pages. Windows decides which one a person sees.
!include /CHARSET=UTF8 "texts.nsh"

# Closes the app if it runs. It has a few seconds to do that itself; what it has not sent yet is saved already.
!macro closeApp
    ${If} ${FileExists} "$INSTDIR\${EXE}"
        # Not ExecWait: if the app hangs, so does this, and the loop has to end it.
        Exec '"$INSTDIR\${EXE}" --quit'
        StrCpy $1 0
        ${Do}
            # Windows does not let anybody write to a program that runs.
            ClearErrors
            FileOpen $0 "$INSTDIR\${EXE}" a
            ${IfNot} ${Errors}
                FileClose $0
                ${Break}
            ${EndIf}
            ${If} $1 = 40
                ExecShellWait "open" "$SYSDIR\taskkill.exe" '/F /IM "${EXE}"' SW_HIDE
                Sleep 1000
                ${Break}
            ${EndIf}
            IntOp $1 $1 + 1
            Sleep 250
        ${Loop}
    ${EndIf}
!macroend

# WebView2 draws the window. Windows 11 has it, and nearly every Windows 10. $0 is empty without it.
!macro findWebView
    ReadRegStr $0 HKLM "SOFTWARE\WOW6432Node\${WEBVIEW}" "pv"
    ${If} $0 == ""
        ReadRegStr $0 HKCU "Software\${WEBVIEW}" "pv"
    ${EndIf}
    ${If} $0 == "0.0.0.0"
        StrCpy $0 ""
    ${EndIf}
!macroend

# Adds the size of a file in bytes to $1.
!macro addSize FILE
    StrCpy $2 0
    FileOpen $0 "${FILE}" r
    FileSeek $0 0 END $2
    FileClose $0
    IntOp $1 $1 + $2
!macroend

Function .onInit
    # The processor Windows was installed for; "x86" is a 32-bit Windows. Read before SetRegView 64: with it, every
    # read fails on a 32-bit Windows, which has no such view.
    ReadRegStr $0 HKLM "SYSTEM\CurrentControlSet\Control\Session Manager\Environment" "PROCESSOR_ARCHITECTURE"
    SetRegView 64
    ${IfNot} ${AtLeastWin10}
    ${OrIf} $0 == "x86"
        MessageBox MB_OK|MB_ICONEXCLAMATION "$(needs_windows)" /SD IDOK
        SetErrorLevel 2
        Quit
    ${EndIf}
FunctionEnd

Function un.onInit
    SetRegView 64
FunctionEnd

Section
    !insertmacro findWebView
    ${If} $0 == ""
        DetailPrint "$(webview)"
        InitPluginsDir
        File "/oname=$PLUGINSDIR\webview2.exe" "MicrosoftEdgeWebview2Setup.exe"
        ExecWait '"$PLUGINSDIR\webview2.exe" /silent /install'
        !insertmacro findWebView
        ${If} $0 == ""
            MessageBox MB_OK|MB_ICONEXCLAMATION "$(needs_webview)" /SD IDOK
            SetErrorLevel 3
            Quit
        ${EndIf}
    ${EndIf}

    !insertmacro closeApp

    # The program may still be in use, for instance when the app runs as administrator and nobody but an administrator may
    # end it. A silent installer leaves the file out then and goes on. It must not write down a version that is not there,
    # so it opens the old app again and says that it failed.
    SetOutPath "$INSTDIR"
    ClearErrors
    File "${EXE}"
    ${If} ${Errors}
        Exec '"$INSTDIR\${EXE}"'
        SetErrorLevel 4
        Quit
    ${EndIf}
    WriteUninstaller "$INSTDIR\uninstall.exe"
    CreateShortcut "$SMPROGRAMS\${NAME}.lnk" "$INSTDIR\${EXE}"

    WriteRegStr HKCU "${UNINSTALL_KEY}" "DisplayName" "${NAME}"
    WriteRegStr HKCU "${UNINSTALL_KEY}" "DisplayVersion" "${VERSION}"
    WriteRegStr HKCU "${UNINSTALL_KEY}" "DisplayIcon" "$INSTDIR\${EXE}"
    WriteRegStr HKCU "${UNINSTALL_KEY}" "Publisher" "${PUBLISHER}"
    WriteRegStr HKCU "${UNINSTALL_KEY}" "InstallLocation" "$INSTDIR"
    WriteRegStr HKCU "${UNINSTALL_KEY}" "UninstallString" '"$INSTDIR\uninstall.exe"'
    WriteRegStr HKCU "${UNINSTALL_KEY}" "QuietUninstallString" '"$INSTDIR\uninstall.exe" /S'
    WriteRegDWORD HKCU "${UNINSTALL_KEY}" "NoModify" 1
    WriteRegDWORD HKCU "${UNINSTALL_KEY}" "NoRepair" 1
    StrCpy $1 0
    !insertmacro addSize "$INSTDIR\${EXE}"
    !insertmacro addSize "$INSTDIR\uninstall.exe"
    IntOp $1 $1 / 1024 # Windows wants kilobytes
    WriteRegDWORD HKCU "${UNINSTALL_KEY}" "EstimatedSize" $1

    # Whoever got here through the page above has agreed to the terms of use, and the app need not ask again. A silent
    # installer (an update, or the Microsoft Store) has shown nothing, so the app asks, unless it has done so before.
    ${If} ${Silent}
        Exec '"$INSTDIR\${EXE}"'
    ${Else}
        Exec '"$INSTDIR\${EXE}" --agreed'
    ${EndIf}
SectionEnd

Section "Uninstall"
    !insertmacro closeApp

    # The app forgets its token itself, and tells the website that it is worthless.
    ExecWait '"$INSTDIR\${EXE}" --disconnect'

    Delete "$INSTDIR\${EXE}"
    Delete "$INSTDIR\uninstall.exe"
    RMDir "$INSTDIR"
    Delete "$SMPROGRAMS\${NAME}.lnk"
    RMDir /r "$APPDATA\${NAME}"
    # WebView2 lets go of its files a moment after the window has closed.
    ${ForEach} $1 1 20 + 1
        RMDir /r "$LOCALAPPDATA\${NAME}"
        ${IfNot} ${FileExists} "$LOCALAPPDATA\${NAME}"
            ${Break}
        ${EndIf}
        Sleep 250
    ${Next}

    DeleteRegValue HKCU "${RUN_KEY}" "${RUN_VALUE}"
    DeleteRegKey HKCU "${UNINSTALL_KEY}"

    # What Windows needs to show notifications
    ReadRegStr $0 HKCU "${NOTIFICATIONS_KEY}" "CustomActivator"
    ${If} $0 != ""
        DeleteRegKey HKCU "Software\Classes\CLSID\$0"
        Delete "$TEMP\${NAME}$0.png"
    ${EndIf}
    DeleteRegKey HKCU "${NOTIFICATIONS_KEY}"
    DeleteRegKey HKCU "Software\${NAME}"
SectionEnd
