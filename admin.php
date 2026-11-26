<?php

// Administrator page: manage the book catalogue and view registered customers.
// Only accounts with role = admin in the users table can open it.

ini_set('display_errors', '0');
require_once __DIR__ . '/auth.php';

$currentUser = authCurrentUser();

if ($currentUser === null) {
    header('Location: login.php', true, 302);
    exit;
}

$loadError = false;
$errors = [];
$flash = null;
$books = [];
$customers = [];
$editBook = null;
$form = ['title' => '', 'author' => '', 'category' => '', 'price' => '', 'stock_quantity' => '', 'description' => ''];

function adminCleanText($value, $maxBytes, $required)
{
    $text = is_string($value) ? trim($value) : '';

    if ($required && $text === '') {
        return null;
    }

    if (
        strlen($text) > $maxBytes
        || preg_match('//u', $text) !== 1
        || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $text) === 1
    ) {
        return null;
    }

    return $text;
}

// Returns [cleanValues, errorMessages] for the book form fields.
function adminValidateBook(array $input)
{
    $errors = [];
    $clean = [];

    $clean['title'] = adminCleanText($input['title'] ?? '', 200, true);
    if ($clean['title'] === null) {
        $errors[] = 'Title is required (up to 200 characters).';
    }

    $clean['author'] = adminCleanText($input['author'] ?? '', 150, true);
    if ($clean['author'] === null) {
        $errors[] = 'Author is required (up to 150 characters).';
    }

    $clean['category'] = adminCleanText($input['category'] ?? '', 80, true);
    if ($clean['category'] === null) {
        $errors[] = 'Category is required (up to 80 characters).';
    }

    $price = isset($input['price']) && is_string($input['price']) ? trim($input['price']) : '';
    if (preg_match('/^\d{1,8}(\.\d{1,2})?$/', $price) !== 1) {
        $errors[] = 'Price must be a number such as 24.95 (up to 8 digits, 2 decimals).';
        $clean['price'] = null;
    } else {
        $clean['price'] = number_format((float) $price, 2, '.', '');
    }

    $stock = isset($input['stock_quantity']) && is_string($input['stock_quantity'])
        ? trim($input['stock_quantity'])
        : '';
    if (preg_match('/^\d{1,7}$/', $stock) !== 1) {
        $errors[] = 'Stock must be a whole number from 0 to 9999999.';
        $clean['stock_quantity'] = null;
    } else {
        $clean['stock_quantity'] = (int) $stock;
    }

    $clean['description'] = adminCleanText($input['description'] ?? '', 2000, false);
    if ($clean['description'] === null) {
        $errors[] = 'Description must be 2000 characters or fewer.';
    }

    return [$clean, $errors];
}

try {
    require_once __DIR__ . '/db.php';

    // Check the role in the database on every request, not only in the session.
    $roleStatement = $pdo->prepare('SELECT role FROM users WHERE user_id = :id LIMIT 1');
    $roleStatement->execute(['id' => $currentUser['user_id']]);
    $roleRow = $roleStatement->fetch();

    if ($roleRow === false || $roleRow['role'] !== 'admin') {
        http_response_code(403);
        ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Access denied - Paper Trail Books</title>
    <link rel="stylesheet" href="css/style.css">
</head>
<body>
<header>
    <h1>Paper Trail Books</h1>
    <nav>
        <a href="index.php">Home</a>
        <a href="catalogue.php">Catalogue</a>
        <a href="login.php">Login</a>
    </nav>
</header>
<main>
    <h2>Access denied</h2>
    <p>This page is only available to administrator accounts.</p>
    <p><a href="index.php">Return to the home page</a></p>
</main>
</body>
</html>
        <?php
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        authVerifyCsrf();

        $action = isset($_POST['action']) && is_string($_POST['action']) ? $_POST['action'] : '';
        $bookIdInput = isset($_POST['book_id']) && is_string($_POST['book_id']) ? $_POST['book_id'] : '';
        $bookId = preg_match('/^\d{1,10}$/', $bookIdInput) === 1 ? (int) $bookIdInput : 0;

        if ($action === 'add' || $action === 'update') {
            [$clean, $errors] = adminValidateBook($_POST);

            if ($action === 'update' && $bookId < 1) {
                $errors[] = 'The book to update was not found.';
            }

            if ($errors === []) {
                if ($action === 'add') {
                    $statement = $pdo->prepare(
                        'INSERT INTO books (title, author, category, price, stock_quantity, description)
                         VALUES (:title, :author, :category, :price, :stock, :description)'
                    );
                    $statement->execute([
                        'title' => $clean['title'],
                        'author' => $clean['author'],
                        'category' => $clean['category'],
                        'price' => $clean['price'],
                        'stock' => $clean['stock_quantity'],
                        'description' => $clean['description'],
                    ]);
                    $_SESSION['admin_flash'] = 'Book added: ' . $clean['title'] . '.';
                } else {
                    $exists = $pdo->prepare('SELECT book_id FROM books WHERE book_id = :id');
                    $exists->execute(['id' => $bookId]);

                    if ($exists->fetch() === false) {
                        $_SESSION['admin_flash'] = 'That book no longer exists.';
                    } else {
                        $statement = $pdo->prepare(
                            'UPDATE books
                             SET title = :title, author = :author, category = :category,
                                 price = :price, stock_quantity = :stock, description = :description
                             WHERE book_id = :id'
                        );
                        $statement->execute([
                            'title' => $clean['title'],
                            'author' => $clean['author'],
                            'category' => $clean['category'],
                            'price' => $clean['price'],
                            'stock' => $clean['stock_quantity'],
                            'description' => $clean['description'],
                            'id' => $bookId,
                        ]);
                        $_SESSION['admin_flash'] = 'Book updated: ' . $clean['title'] . '.';
                    }
                }

                header('Location: admin.php', true, 303);
                exit;
            }

            // Validation failed: show the form again with what was typed.
            foreach (array_keys($form) as $field) {
                $form[$field] = isset($_POST[$field]) && is_string($_POST[$field]) ? $_POST[$field] : '';
            }

            if ($action === 'update' && $bookId > 0) {
                $editBook = ['book_id' => $bookId];
            }
        } elseif ($action === 'delete') {
            if ($bookId < 1) {
                $_SESSION['admin_flash'] = 'The book to delete was not found.';
            } else {
                $statement = $pdo->prepare('DELETE FROM books WHERE book_id = :id');
                $statement->execute(['id' => $bookId]);
                $_SESSION['admin_flash'] = $statement->rowCount() > 0
                    ? 'Book deleted.'
                    : 'That book no longer exists.';
            }

            header('Location: admin.php', true, 303);
            exit;
        } else {
            http_response_code(400);
            exit('Unknown action.');
        }
    }

    if (isset($_SESSION['admin_flash']) && is_string($_SESSION['admin_flash'])) {
        $flash = $_SESSION['admin_flash'];
        unset($_SESSION['admin_flash']);
    }

    // Open the edit form when ?edit=ID is present (and no failed form is being shown).
    if ($editBook === null && isset($_GET['edit']) && is_string($_GET['edit'])
        && preg_match('/^\d{1,10}$/', $_GET['edit']) === 1) {
        $statement = $pdo->prepare(
            'SELECT book_id, title, author, category, price, stock_quantity, description
             FROM books WHERE book_id = :id'
        );
        $statement->execute(['id' => (int) $_GET['edit']]);
        $found = $statement->fetch();

        if ($found !== false) {
            $editBook = $found;
            $form = [
                'title' => (string) $found['title'],
                'author' => (string) $found['author'],
                'category' => (string) $found['category'],
                'price' => number_format((float) $found['price'], 2, '.', ''),
                'stock_quantity' => (string) $found['stock_quantity'],
                'description' => (string) $found['description'],
            ];
        }
    }

    $books = $pdo->query(
        'SELECT book_id, title, author, category, price, stock_quantity
         FROM books ORDER BY title'
    )->fetchAll();

    // password_hash is deliberately not selected.
    $customers = $pdo->query(
        'SELECT user_id, full_name, email, role, created_at
         FROM users ORDER BY user_id DESC LIMIT 100'
    )->fetchAll();
} catch (Throwable $exception) {
    http_response_code(500);
    $loadError = true;
    error_log('Paper Trail Books admin page failure.');
}

$csrf = authEscape($_SESSION['auth_csrf_token']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Administrator - Paper Trail Books</title>
    <link rel="stylesheet" href="css/style.css">
    <link rel="stylesheet" href="css/admin.css">
</head>
<body>

<header>
    <h1>Paper Trail Books</h1>
    <nav>
        <a href="index.php">Home</a>
        <a href="catalogue.php">Catalogue</a>
        <a href="cart.php">Cart</a>
        <a href="login.php">Login</a>
        <a href="register.php">Register</a>
        <a href="admin.php" aria-current="page">Administrator</a>
    </nav>
</header>

<main class="admin-page">
    <h2>Administrator Dashboard</h2>
    <p>
        Signed in as <?= authEscape($currentUser['full_name']) ?>
        (<?= authEscape($currentUser['role']) ?>).
    </p>

    <p class="admin-note">
        <strong>Demonstration only:</strong> use fictional books and test accounts.
        Orders and payments are not part of this demonstration.
    </p>

    <?php if ($loadError): ?>
        <p role="alert">The administration area is temporarily unavailable. Please try again later.</p>
    <?php else: ?>

        <?php if ($flash !== null): ?>
            <p class="admin-flash" role="status"><?= authEscape($flash) ?></p>
        <?php endif; ?>

        <?php if ($errors !== []): ?>
            <div role="alert" class="admin-errors">
                <ul>
                    <?php foreach ($errors as $error): ?>
                        <li><?= authEscape($error) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <section>
            <h3><?= $editBook !== null ? 'Edit book' : 'Add a book' ?></h3>

            <form action="admin.php" method="post" class="admin-form">
                <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                <input type="hidden" name="action" value="<?= $editBook !== null ? 'update' : 'add' ?>">
                <?php if ($editBook !== null): ?>
                    <input type="hidden" name="book_id" value="<?= (int) $editBook['book_id'] ?>">
                <?php endif; ?>

                <label for="title">Title</label>
                <input type="text" id="title" name="title" maxlength="200" required
                       value="<?= authEscape($form['title']) ?>">

                <label for="author">Author</label>
                <input type="text" id="author" name="author" maxlength="150" required
                       value="<?= authEscape($form['author']) ?>">

                <label for="category">Category</label>
                <input type="text" id="category" name="category" maxlength="80" required
                       value="<?= authEscape($form['category']) ?>">

                <label for="price">Price (AUD)</label>
                <input type="text" id="price" name="price" inputmode="decimal" maxlength="11" required
                       value="<?= authEscape($form['price']) ?>">

                <label for="stock_quantity">Stock quantity</label>
                <input type="text" id="stock_quantity" name="stock_quantity" inputmode="numeric" maxlength="7" required
                       value="<?= authEscape($form['stock_quantity']) ?>">

                <label for="description">Description</label>
                <textarea id="description" name="description" rows="3" maxlength="2000"><?= authEscape($form['description']) ?></textarea>

                <div class="admin-form-buttons">
                    <button type="submit"><?= $editBook !== null ? 'Save changes' : 'Add book' ?></button>
                    <?php if ($editBook !== null): ?>
                        <a href="admin.php">Cancel</a>
                    <?php endif; ?>
                </div>
            </form>
        </section>

        <section>
            <h3>Books (<?= count($books) ?>)</h3>

            <?php if ($books === []): ?>
                <p>No books in the catalogue yet.</p>
            <?php else: ?>
                <div class="admin-table-wrap">
                <table class="admin-table">
                    <thead>
                        <tr>
                            <th>ID</th><th>Title</th><th>Author</th><th>Category</th>
                            <th>Price (AUD)</th><th>Stock</th><th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($books as $book): ?>
                        <tr>
                            <td><?= (int) $book['book_id'] ?></td>
                            <td><?= authEscape($book['title']) ?></td>
                            <td><?= authEscape($book['author']) ?></td>
                            <td><?= authEscape($book['category']) ?></td>
                            <td><?= number_format((float) $book['price'], 2) ?></td>
                            <td><?= (int) $book['stock_quantity'] ?></td>
                            <td class="admin-actions">
                                <a href="admin.php?edit=<?= (int) $book['book_id'] ?>">Edit</a>
                                <form action="admin.php" method="post"
                                      onsubmit="return confirm('Delete this book?');">
                                    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="book_id" value="<?= (int) $book['book_id'] ?>">
                                    <button type="submit" class="admin-delete">Delete</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
            <?php endif; ?>
        </section>

        <section>
            <h3>Registered customers (<?= count($customers) ?>)</h3>
            <p>Read-only list. Use fictional test accounts only.</p>

            <?php if ($customers === []): ?>
                <p>No accounts yet.</p>
            <?php else: ?>
                <div class="admin-table-wrap">
                <table class="admin-table">
                    <thead>
                        <tr><th>ID</th><th>Name</th><th>Email</th><th>Role</th><th>Registered</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($customers as $customer): ?>
                        <tr>
                            <td><?= (int) $customer['user_id'] ?></td>
                            <td><?= authEscape($customer['full_name']) ?></td>
                            <td><?= authEscape($customer['email']) ?></td>
                            <td><?= authEscape($customer['role']) ?></td>
                            <td><?= authEscape($customer['created_at']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
            <?php endif; ?>
        </section>

    <?php endif; ?>

    <form action="logout.php" method="post">
        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
        <button type="submit">Logout</button>
    </form>
</main>

</body>
</html>
