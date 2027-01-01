; Nome do acesso remoto com a nossa marca: o mesmo de nomeRemoto em acesso.go.
!define REMOTO "InfoSaoJoseRemoto"
Unicode true
Target amd64-unicode
!include MUI2.nsh
!include nsDialogs.nsh
!include FileFunc.nsh
!include x64.nsh
!include LogicLib.nsh
!include WinVer.nsh

!ifndef SERVIDOR
  !define SERVIDOR ""
!endif
!define PRODUTO "São José Cyber Security"
!define VERSAO "1.1.0"
!define CHAVE "Software\Microsoft\Windows\CurrentVersion\Uninstall\SJCyberSecurity"

Name "${PRODUTO}"
OutFile "${SAIDA}"
InstallDir "$PROGRAMFILES64\Sao Jose Cyber Security"
RequestExecutionLevel admin
SetCompressor /SOLID lzma
BrandingText "Informática São José"
VIProductVersion "${VERSAO}.0"
VIAddVersionKey /LANG=1046 "ProductName" "${PRODUTO}"
VIAddVersionKey /LANG=1046 "CompanyName" "Informática São José"
VIAddVersionKey /LANG=1046 "FileDescription" "Instalador ${PRODUTO}"
VIAddVersionKey /LANG=1046 "FileVersion" "${VERSAO}"
VIAddVersionKey /LANG=1046 "ProductVersion" "${VERSAO}"
VIAddVersionKey /LANG=1046 "LegalCopyright" "Informática São José"

Var Servidor
Var Codigo
Var CampoS
Var CampoC
Var JaAtivo

!define MUI_ICON "..\recursos\sj.ico"
!define MUI_UNICON "..\recursos\sj.ico"
!define MUI_WELCOMEFINISHPAGE_BITMAP "..\recursos\lateral.bmp"
!define MUI_ABORTWARNING
!define MUI_WELCOMEPAGE_TITLE "${PRODUTO}"
!define MUI_WELCOMEPAGE_TEXT "Este assistente instala o monitoramento da Informática São José neste computador.$\r$\n$\r$\nTenha em mãos o código de ativação."
!insertmacro MUI_PAGE_WELCOME
!define MUI_PAGE_HEADER_TEXT "O que o programa monitora"
!define MUI_PAGE_HEADER_SUBTEXT "Leia antes de continuar."
!define MUI_LICENSEPAGE_TEXT_BOTTOM "Clique em Concordo se a instalação foi autorizada."
!insertmacro MUI_PAGE_LICENSE "AVISO.txt"
Page custom PaginaAtivacao SairAtivacao
!insertmacro MUI_PAGE_INSTFILES
!define MUI_FINISHPAGE_TITLE "Instalação concluída"
!define MUI_FINISHPAGE_TEXT "A máquina aparece no painel em até um minuto.$\r$\n$\r$\nSuporte: (41) 3283-0558"
!insertmacro MUI_PAGE_FINISH
!insertmacro MUI_UNPAGE_CONFIRM
!insertmacro MUI_UNPAGE_INSTFILES
!insertmacro MUI_LANGUAGE "PortugueseBR"

Function .onInit
  ${IfNot} ${RunningX64}
  ${OrIfNot} ${AtLeastWin10}
    MessageBox MB_ICONSTOP "É necessário Windows 10, Windows Server 2016 ou mais novo, de 64 bits." /SD IDOK
    SetErrorLevel 3
    Abort
  ${EndIf}
  SetRegView 64
  StrCpy $INSTDIR "$PROGRAMFILES64\Sao Jose Cyber Security"
  StrCpy $Servidor "${SERVIDOR}"
  ${GetParameters} $0
  ClearErrors
  ${GetOptions} $0 "/SERVIDOR=" $1
  ${IfNot} ${Errors}
    StrCpy $Servidor $1
  ${EndIf}
  ClearErrors
  ${GetOptions} $0 "/CODIGO=" $1
  ${IfNot} ${Errors}
    StrCpy $Codigo $1
  ${EndIf}
  StrCpy $JaAtivo "0"
  ${If} ${FileExists} "$INSTDIR\dados\config.json"
    StrCpy $JaAtivo "1"
  ${EndIf}
FunctionEnd

Function PaginaAtivacao
  !insertmacro MUI_HEADER_TEXT "Ativação" "Vincule este computador ao cliente."
  nsDialogs::Create 1018
  Pop $0
  ${If} $JaAtivo == "1"
    ${NSD_CreateLabel} 0 0 100% 24u "Este computador já está ativado. Deixe o código em branco para só atualizar o programa."
    Pop $0
  ${Else}
    ${NSD_CreateLabel} 0 0 100% 24u "Digite o código recebido da Informática São José."
    Pop $0
  ${EndIf}
  ${NSD_CreateLabel} 0 32u 100% 10u "Código de ativação"
  Pop $0
  ${NSD_CreateText} 0 43u 100% 14u "$Codigo"
  Pop $CampoC
  ${NSD_CreateLabel} 0 68u 100% 10u "Endereço do painel"
  Pop $0
  ${NSD_CreateText} 0 79u 100% 14u "$Servidor"
  Pop $CampoS
  ${NSD_SetFocus} $CampoC
  nsDialogs::Show
FunctionEnd

Function SairAtivacao
  ${NSD_GetText} $CampoC $Codigo
  ${NSD_GetText} $CampoS $Servidor
  ${If} $JaAtivo == "1"
  ${AndIf} $Codigo == ""
    Return
  ${EndIf}
  ${If} $Codigo == ""
  ${OrIf} $Servidor == ""
    MessageBox MB_ICONEXCLAMATION "Preencha o código e o endereço do painel."
    Abort
  ${EndIf}
FunctionEnd

Section
  SetRegView 64
  nsExec::Exec '"$SYSDIR\sc.exe" stop SJCyberSecurity'
  Pop $0
  ${If} $0 == 0
    Sleep 5000
  ${EndIf}
  SetOutPath "$INSTDIR"
  nsExec::Exec '"$SYSDIR\taskkill.exe" /F /IM sjcyber-bandeja.exe'
  Pop $0
  File "..\saida\sjcyber.exe"
  File "..\saida\sjcyber-bandeja.exe"
  File "LICENCAS.txt"
  File "/oname=AVISO.txt" "AVISO.txt"

  ${If} $Codigo != ""
    DetailPrint "Ativando este computador..."
    Delete "$PLUGINSDIR\erro.txt"
    InitPluginsDir
    nsExec::Exec '"$INSTDIR\sjcyber.exe" ativar --servidor "$Servidor" --codigo "$Codigo" --erro-em "$PLUGINSDIR\erro.txt"'
    Pop $0
    ${If} $0 != 0
      StrCpy $1 "Falha na ativação."
      ClearErrors
      FileOpen $2 "$PLUGINSDIR\erro.txt" r
      ${IfNot} ${Errors}
        FileReadUTF16LE $2 $1
        FileClose $2
      ${EndIf}
      DetailPrint "$1"
      ${If} $JaAtivo == "1"
        nsExec::Exec '"$INSTDIR\sjcyber.exe" instalar-servico'
        Pop $0
      ${Else}
        SetOutPath "$TEMP"
        RMDir /r "$INSTDIR"
      ${EndIf}
      MessageBox MB_ICONSTOP "$1$\r$\n$\r$\nConfira o código e o endereço e tente de novo." /SD IDOK
      SetErrorLevel 2
      Abort
    ${EndIf}
  ${ElseIf} $JaAtivo == "0"
    SetOutPath "$TEMP"
    RMDir /r "$INSTDIR"
    MessageBox MB_ICONSTOP "Informe o código de ativação." /SD IDOK
    SetErrorLevel 2
    Abort
  ${EndIf}

  DetailPrint "Iniciando o serviço..."
  nsExec::Exec '"$INSTDIR\sjcyber.exe" instalar-servico'
  Pop $0
  ${If} $0 != 0
    MessageBox MB_ICONSTOP "O computador foi ativado, mas o serviço não iniciou. Reinicie o Windows e, se continuar, ligue para (41) 3283-0558." /SD IDOK
    SetErrorLevel 4
  ${EndIf}

  ; Acesso remoto: embutido na compilação (pasta extras) ou ao lado do instalador.
  ; $3 = programa a instalar, $4 = caminho sem ".exe" onde ele fica depois.
  StrCpy $3 ""
!if /FileExists "..\extras\${REMOTO}.exe"
  InitPluginsDir
  File "/oname=$PLUGINSDIR\${REMOTO}.exe" "..\extras\${REMOTO}.exe"
  StrCpy $3 "$PLUGINSDIR\${REMOTO}.exe"
  StrCpy $4 "$PROGRAMFILES64\${REMOTO}\${REMOTO}"
!else if /FileExists "..\extras\rustdesk.exe"
  InitPluginsDir
  File "/oname=$PLUGINSDIR\rustdesk.exe" "..\extras\rustdesk.exe"
  StrCpy $3 "$PLUGINSDIR\rustdesk.exe"
  StrCpy $4 "$PROGRAMFILES64\RustDesk\rustdesk"
!else
  ${If} ${FileExists} "$EXEDIR\${REMOTO}.exe"
    StrCpy $3 "$EXEDIR\${REMOTO}.exe"
    StrCpy $4 "$PROGRAMFILES64\${REMOTO}\${REMOTO}"
  ${ElseIf} ${FileExists} "$EXEDIR\rustdesk.exe"
    StrCpy $3 "$EXEDIR\rustdesk.exe"
    StrCpy $4 "$PROGRAMFILES64\RustDesk\rustdesk"
  ${EndIf}
!endif
  ${If} $3 != ""
  ${AndIfNot} ${FileExists} "$4.exe"
    DetailPrint "Instalando o acesso remoto..."
    nsExec::Exec /TIMEOUT=120000 '"$3" --silent-install'
    Pop $0
    Sleep 8000
    ${If} ${FileExists} "$4.exe"
      nsExec::Exec /TIMEOUT=60000 '"$4.exe" --install-service'
      Pop $0
    ${EndIf}
  ${EndIf}

  WriteRegStr HKLM "Software\Microsoft\Windows\CurrentVersion\Run" "SJCyberSecurity" '"$INSTDIR\sjcyber-bandeja.exe"'
  ; O Explorer abre o ícone com o usuário comum, sem privilégio de administrador.
  Exec '"$WINDIR\explorer.exe" "$INSTDIR\sjcyber-bandeja.exe"'

  ; Atalho que abre a janela com o botão do WhatsApp. Só na primeira vez: se apagarem, não volta.
  ReadRegStr $0 HKLM "${CHAVE}" "AtalhoCriado"
  ${If} $0 != "1"
    SetShellVarContext all
    CreateShortcut "$DESKTOP\Suporte São José.lnk" "$INSTDIR\sjcyber-bandeja.exe" "suporte" "$INSTDIR\sjcyber-bandeja.exe" 0 SW_SHOWNORMAL "" "Solicitar suporte à Informática São José"
    CreateShortcut "$SMPROGRAMS\Suporte São José.lnk" "$INSTDIR\sjcyber-bandeja.exe" "suporte" "$INSTDIR\sjcyber-bandeja.exe" 0 SW_SHOWNORMAL "" "Solicitar suporte à Informática São José"
    SetShellVarContext current
    WriteRegStr HKLM "${CHAVE}" "AtalhoCriado" "1"
  ${EndIf}

  WriteUninstaller "$INSTDIR\remover.exe"
  WriteRegStr HKLM "${CHAVE}" "DisplayName" "${PRODUTO}"
  WriteRegStr HKLM "${CHAVE}" "DisplayVersion" "${VERSAO}"
  WriteRegStr HKLM "${CHAVE}" "Publisher" "Informática São José"
  WriteRegStr HKLM "${CHAVE}" "HelpTelephone" "(41) 3283-0558"
  WriteRegStr HKLM "${CHAVE}" "DisplayIcon" "$INSTDIR\sjcyber.exe"
  WriteRegStr HKLM "${CHAVE}" "UninstallString" '"$INSTDIR\remover.exe"'
  WriteRegStr HKLM "${CHAVE}" "QuietUninstallString" '"$INSTDIR\remover.exe" /S'
  WriteRegDWORD HKLM "${CHAVE}" "NoModify" 1
  WriteRegDWORD HKLM "${CHAVE}" "NoRepair" 1
SectionEnd

Section "Uninstall"
  SetRegView 64
  nsExec::Exec '"$INSTDIR\sjcyber.exe" remover'
  Pop $0
  nsExec::Exec '"$SYSDIR\taskkill.exe" /F /IM sjcyber-bandeja.exe'
  Pop $0
  Sleep 500
  DeleteRegValue HKLM "Software\Microsoft\Windows\CurrentVersion\Run" "SJCyberSecurity"
  SetShellVarContext all
  Delete "$DESKTOP\Suporte São José.lnk"
  Delete "$SMPROGRAMS\Suporte São José.lnk"
  SetShellVarContext current
  Delete "$INSTDIR\sjcyber-bandeja.exe"
  Delete "$INSTDIR\estado.json"
  Delete "$INSTDIR\sjcyber.exe"
  Delete "$INSTDIR\sjcyber.exe.velho"
  Delete "$INSTDIR\sjcyber.exe.novo"
  Delete "$INSTDIR\LICENCAS.txt"
  Delete "$INSTDIR\AVISO.txt"
  Delete "$INSTDIR\remover.exe"
  RMDir /r "$INSTDIR\dados"
  RMDir "$INSTDIR"
  DeleteRegKey HKLM "${CHAVE}"
SectionEnd
