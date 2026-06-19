<?php
// Evitar múltiplos includes
if (!defined('DB_INIT')) {
    define('DB_INIT', true);

    $dbPath = dirname(__DIR__) . '/db/database.sqlite';

    try {
        $pdo = new PDO("sqlite:" . $dbPath);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        // Criar tabela de usuários
        $pdo->exec("CREATE TABLE IF NOT EXISTS users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            email TEXT NOT NULL UNIQUE,
            username TEXT NOT NULL UNIQUE,
            password TEXT NOT NULL,
            role TEXT NOT NULL DEFAULT 'admin'
        )");

        // Criar tabela de produtos
        $pdo->exec("CREATE TABLE IF NOT EXISTS products (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            category TEXT NOT NULL,
            price REAL NOT NULL,
            stock INTEGER NOT NULL DEFAULT 0,
            description TEXT,
            image_url TEXT
        )");

        // Verificar e criar usuário administrador padrão (admin / #limpamais)
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE username = 'admin'");
        $stmt->execute();
        if ($stmt->fetchColumn() == 0) {
            $hashedPassword = password_hash('#limpamais', PASSWORD_DEFAULT);
            $insertUser = $pdo->prepare("INSERT INTO users (name, email, username, password, role) VALUES (:name, :email, :username, :password, :role)");
            $insertUser->execute([
                ':name' => 'Administrador',
                ':email' => 'admin@limpamais.com.br',
                ':username' => 'admin',
                ':password' => $hashedPassword,
                ':role' => 'admin'
            ]);
        }

        // Se a tabela de produtos estiver vazia, cadastrar alguns produtos de exemplo nas categorias "Desinfetante" e "Sabão"
        $stmtProd = $pdo->prepare("SELECT COUNT(*) FROM products");
        $stmtProd->execute();
        if ($stmtProd->fetchColumn() == 0) {
            $insertProduct = $pdo->prepare("INSERT INTO products (name, category, price, stock, description, image_url) VALUES (:name, :category, :price, :stock, :description, :image_url)");
            
            // Exemplo 1: Desinfetante
            $insertProduct->execute([
                ':name' => 'Desinfetante UAU Lavanda Premium 1L',
                ':category' => 'Desinfetante',
                ':price' => 8.90,
                ':stock' => 15,
                ':description' => 'Desinfetante de alto rendimento com fragrância prolongada de lavanda. Elimina 99,9% dos germes e bactérias.',
                ':image_url' => 'https://images.unsplash.com/photo-1631729371254-42c2892f0e6e?w=800&q=80'
            ]);

            // Exemplo 2: Sabão
            $insertProduct->execute([
                ':name' => 'Lava Roupas Líquido OMO Proteção 2L',
                ':category' => 'Sabão',
                ':price' => 24.50,
                ':stock' => 8,
                ':description' => 'Sabão líquido OMO com poder ativo concentrado. Penetra nas fibras para remover as manchas mais difíceis sem agredir as cores.',
                ':image_url' => 'images/photo-1584813470613-5b1c1cad3d69.avif'
            ]);
        }

    } catch (PDOException $e) {
        die("Erro ao conectar ao banco de dados: " . $e->getMessage());
    }
}
?>
