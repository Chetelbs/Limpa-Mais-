<?php
header('Content-Type: application/json');

// Configurações
$storageFile = 'respostas.json';
$uploadDir = 'uploads/';

// Criar pasta de uploads se não existir
if (!file_exists($uploadDir)) {
    mkdir($uploadDir, 0777, true);
}

// Processar dados do formulário (POST tradicional ou Fetch)
$data = $_POST;
$response = ['status' => 'error', 'message' => 'Ocorreu um erro ao salvar.'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $newEntry = [
        'id' => uniqid(),
        'timestamp' => date('Y-m-d H:i:s'),
        'nome' => $data['nome'] ?? '',
        'contato' => $data['contato'] ?? '',
        'cargo' => $data['cargo'] ?? '',
        'identidade' => $data['identidade'] ?? '',
        'historia' => $data['historia'] ?? '',
        'valores' => $data['valores'] ?? '',
        'tom_voz' => $data['tom_voz'] ?? '',
        'linguagem' => $data['linguagem'] ?? '',
        'elementos' => $data['elementos'] ?? '',
        'estilo_foto' => $data['estilo_foto'] ?? '',
        'diferencial' => $data['diferencial'] ?? '',
        'sentimento' => $data['sentimento'] ?? '',
        'cta' => $data['cta'] ?? '',
        'referencias' => $data['referencias'] ?? '',
        'logo_cliente' => null
    ];

    // Lidar com Upload de Logo
    if (isset($_FILES['logo_cliente']) && $_FILES['logo_cliente']['error'] === UPLOAD_ERR_OK) {
        $fileTmpPath = $_FILES['logo_cliente']['tmp_name'];
        $fileName = $_FILES['logo_cliente']['name'];
        $fileSize = $_FILES['logo_cliente']['size'];
        $fileType = $_FILES['logo_cliente']['type'];
        $fileNameCmps = explode(".", $fileName);
        $fileExtension = strtolower(end($fileNameCmps));

        // Limpar nome do arquivo
        $newFileName = md5(time() . $fileName) . '.' . $fileExtension;
        $dest_path = $uploadDir . $newFileName;

        if (move_uploaded_file($fileTmpPath, $dest_path)) {
            $newEntry['logo_cliente'] = $newFileName;
        }
    }

    // Carregar respostas existentes
    $existingEntries = [];
    if (file_exists($storageFile)) {
        $existingEntries = json_decode(file_get_contents($storageFile), true) ?: [];
    }

    // Adicionar nova entrada
    $existingEntries[] = $newEntry;

    // Salvar de volta
    if (file_put_contents($storageFile, json_encode($existingEntries, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE))) {
        $response = ['status' => 'success', 'message' => "Respostas enviadas com sucesso!\nEntraremos em contato em breve!"];
    }
}

echo json_encode($response);
?>
