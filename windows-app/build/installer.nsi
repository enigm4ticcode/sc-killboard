# The installer: for one person, without administrator rights, and with a single button to press. build/Dockerfile
# runs it. It needs /DVERSION=1.0.0.

Unicode true
SetCompressor /SOLID lzma
# Leave out the files' dates, which change with every build, so that the same source gives the same installer.
SetDateSave off
ManifestDPIAware true
RequestExecutionLevel user

!include "MUI2.nsh"
!include "x64.nsh"
!include "WinVer.nsh"
!include "FileFunc.nsh"

# The names the app uses for its files and its entries in the registry, see cmd/sc-killboard/main.go.
!define NAME "SC Killboard"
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

!define MUI_PAGE_HEADER_TEXT "Install ${NAME}"
!define MUI_PAGE_HEADER_SUBTEXT "It puts your Star Citizen kills on the website while you play."
!define MUI_LICENSEPAGE_TEXT_TOP "About ${NAME}:"
!define MUI_LICENSEPAGE_TEXT_BOTTOM "Press Install. ${NAME} then opens by itself."
!define MUI_LICENSEPAGE_BUTTON "&Install"
!insertmacro MUI_PAGE_LICENSE "notice.txt"
!insertmacro MUI_PAGE_INSTFILES

!define MUI_UNCONFIRMPAGE_TEXT_TOP "This removes ${NAME}, its settings and the connection to your account from this PC. Your kills stay on the website."
!insertmacro MUI_UNPAGE_CONFIRM
!insertmacro MUI_UNPAGE_INSTFILES

!insertmacro MUI_LANGUAGE "English"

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
                nsExec::Exec '"$SYSDIR\taskkill.exe" /F /IM "${EXE}"'
                Pop $0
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

Function .onInit
    SetRegView 64
    ${IfNot} ${AtLeastWin10}
    ${OrIf} ${IsNativeIA32}
        MessageBox MB_OK|MB_ICONEXCLAMATION "${NAME} needs a 64-bit Windows 10 or 11." /SD IDOK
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
        DetailPrint "Installing Microsoft WebView2"
        InitPluginsDir
        File "/oname=$PLUGINSDIR\webview2.exe" "MicrosoftEdgeWebview2Setup.exe"
        ExecWait '"$PLUGINSDIR\webview2.exe" /silent /install'
        !insertmacro findWebView
        ${If} $0 == ""
            MessageBox MB_OK|MB_ICONEXCLAMATION "${NAME} needs WebView2, a part of Windows that could not be downloaded. Check your internet connection and start this installer again." /SD IDOK
            SetErrorLevel 3
            Quit
        ${EndIf}
    ${EndIf}

    !insertmacro closeApp

    SetOutPath "$INSTDIR"
    File "${EXE}"
    WriteUninstaller "$INSTDIR\uninstall.exe"
    CreateShortcut "$SMPROGRAMS\${NAME}.lnk" "$INSTDIR\${EXE}"

    WriteRegStr HKCU "${UNINSTALL_KEY}" "DisplayName" "${NAME}"
    WriteRegStr HKCU "${UNINSTALL_KEY}" "DisplayVersion" "${VERSION}"
    WriteRegStr HKCU "${UNINSTALL_KEY}" "DisplayIcon" "$INSTDIR\${EXE}"
    WriteRegStr HKCU "${UNINSTALL_KEY}" "Publisher" "${NAME}"
    WriteRegStr HKCU "${UNINSTALL_KEY}" "InstallLocation" "$INSTDIR"
    WriteRegStr HKCU "${UNINSTALL_KEY}" "UninstallString" '"$INSTDIR\uninstall.exe"'
    WriteRegStr HKCU "${UNINSTALL_KEY}" "QuietUninstallString" '"$INSTDIR\uninstall.exe" /S'
    WriteRegDWORD HKCU "${UNINSTALL_KEY}" "NoModify" 1
    WriteRegDWORD HKCU "${UNINSTALL_KEY}" "NoRepair" 1
    ${GetSize} "$INSTDIR" "/S=0K" $0 $1 $2
    WriteRegDWORD HKCU "${UNINSTALL_KEY}" "EstimatedSize" $0

    Exec '"$INSTDIR\${EXE}"'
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
