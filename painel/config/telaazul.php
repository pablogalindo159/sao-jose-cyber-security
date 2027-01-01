<?php

// Códigos mais comuns de tela azul: [nome do Windows, por onde começar].
return [
    '0x0000000A' => ['IRQL_NOT_LESS_OR_EQUAL', 'driver ou memória'],
    '0x0000001A' => ['MEMORY_MANAGEMENT', 'teste a memória RAM'],
    '0x0000001E' => ['KMODE_EXCEPTION_NOT_HANDLED', 'driver'],
    '0x00000024' => ['NTFS_FILE_SYSTEM', 'disco ou sistema de arquivos'],
    '0x0000003B' => ['SYSTEM_SERVICE_EXCEPTION', 'driver ou arquivo do sistema'],
    '0x00000050' => ['PAGE_FAULT_IN_NONPAGED_AREA', 'memória RAM, driver ou antivírus'],
    '0x0000007A' => ['KERNEL_DATA_INPAGE_ERROR', 'disco ou cabo do disco'],
    '0x0000007B' => ['INACCESSIBLE_BOOT_DEVICE', 'disco ou controladora'],
    '0x0000007E' => ['SYSTEM_THREAD_EXCEPTION_NOT_HANDLED', 'driver'],
    '0x0000007F' => ['UNEXPECTED_KERNEL_MODE_TRAP', 'memória RAM ou aquecimento'],
    '0x0000009F' => ['DRIVER_POWER_STATE_FAILURE', 'driver, comum em rede e vídeo'],
    '0x000000BE' => ['ATTEMPTED_WRITE_TO_READONLY_MEMORY', 'driver'],
    '0x000000C2' => ['BAD_POOL_CALLER', 'driver'],
    '0x000000C4' => ['DRIVER_VERIFIER_DETECTED_VIOLATION', 'driver'],
    '0x000000D1' => ['DRIVER_IRQL_NOT_LESS_OR_EQUAL', 'driver, comum em rede'],
    '0x000000EF' => ['CRITICAL_PROCESS_DIED', 'disco ou arquivo do sistema'],
    '0x000000F4' => ['CRITICAL_OBJECT_TERMINATION', 'disco'],
    '0x00000101' => ['CLOCK_WATCHDOG_TIMEOUT', 'processador ou aquecimento'],
    '0x00000116' => ['VIDEO_TDR_FAILURE', 'placa ou driver de vídeo'],
    '0x00000119' => ['VIDEO_SCHEDULER_INTERNAL_ERROR', 'placa ou driver de vídeo'],
    '0x00000124' => ['WHEA_UNCORRECTABLE_ERROR', 'defeito em peça: processador, memória, placa ou fonte'],
    '0x00000133' => ['DPC_WATCHDOG_VIOLATION', 'driver ou SSD'],
    '0x00000139' => ['KERNEL_SECURITY_CHECK_FAILURE', 'driver ou memória RAM'],
    '0x00000154' => ['UNEXPECTED_STORE_EXCEPTION', 'disco'],
];
