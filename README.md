# Idempotent Shoe Order System (React.js + PHP + MySQL)

A full-stack order checkout system engineered to prevent duplicate orders under real-world failure conditions—such as slow networks, impatient double-clicks, browser refreshes (`F5`), network timeouts, and simultaneous race conditions.

## The Problem
When a customer clicks **Confirm Order** on a slow connection, the UI may appear unresponsive. Clicking twice, refreshing the page mid-request, or retrying after a network timeout can trigger multiple `POST` requests—charging the customer twice and overselling inventory.

## Multi-Layer Protection Architecture

### 1. Frontend & Browser Layer (`React.js`)
* **Synchronous `useRef` Lock:** React `useState` updates asynchronously; `useRef` provides an immediate synchronous lock to block rapid double-clicks within milliseconds.
* **Button State Disable:** Disables the submit button and inputs while an in-flight request is active.
* **Persistent `sessionStorage` Key:** Generates a UUID (`X-Idempotency-Key`) per checkout session and stores it in `sessionStorage`. If the user refreshes the page or retries after a timeout, the exact same key is resent. The key is cleared only after a confirmed server response.

### 2. Backend API Layer (`PHP 8+ / PDO`)
* **Idempotency Lookup:** Checks if the incoming `X-Idempotency-Key` already exists before creating a new record, returning the original order (`200 OK`) instead of creating a duplicate.
* **Payload Integrity (`SHA-256` Hash):** Computes a hash of `customer_name`, `product_id`, and `quantity`. If a client attempts to reuse an existing idempotency key with modified order data, the server rejects it with `422 Unprocessable Entity`.
* **Atomic Transactions:** Wraps inventory checks, order insertion, and stock deduction inside a database transaction (`beginTransaction()` / `commit()`).

### 3. Database Layer (`MySQL / InnoDB`)
* **Unique Constraint:** Enforces `UNIQUE KEY uq_idempotency_key (idempotency_key)` at the schema level.
* **Race Condition Handling (`INSERT IGNORE`):** If two identical requests hit the server in the exact same millisecond, MySQL safely ignores the second insert without crashing.
* **Pessimistic Row Locking (`SELECT ... FOR UPDATE`):** Locks the product row during checkout so stock decrements accurately once per valid order.

---

## Project Structure

```text
idempotent-shoe-order-system/
├── backend/
│   └── order.php                  # Idempotent REST API endpoint with PDO transactions
├── database/
│   └── schema.sql                 # MySQL tables (products & orders) with UNIQUE constraint
├── frontend/
│   ├── src/
│   │   ├── components/
│   │   │   └── OrderCheckout.jsx  # React checkout UI with useRef & sessionStorage locks
│   │   ├── App.jsx
│   │   └── main.jsx
│   ├── index.html
│   └── package.json
├── .gitignore
└── README.md
```

---

## Setup & Installation

### 1. Database Setup (MySQL)
1. Open phpMyAdmin or MySQL CLI.
2. Import or run `database/schema.sql` to create the `shoe_shop` database, `products` table, and `orders` table.

### 2. Backend Setup (PHP)
1. Place the project folder inside your local server directory (e.g., `htdocs/idempotent-shoe-order-system/` for XAMPP or `www/` for Laragon).
2. Update the database credentials in `backend/order.php` if needed (default: `host=localhost`, `dbname=shoe_shop`, `user=root`, `password=""`).

### 3. Frontend Setup (React.js)
1. Navigate to the `frontend` directory and install dependencies:
   ```bash
   cd frontend
   npm install
   ```
2. Update `API_URL` in `frontend/src/components/OrderCheckout.jsx` if your local PHP path differs.
3. Start the development server:
   ```bash
   npm run dev
   ```

---

## Engineering Q&A

**1. Where can duplicate orders happen, and how did you prevent them?**
* **UI Level (Rapid Double-Clicks):** Prevented using both React `disabled` state and a synchronous `useRef` lock to eliminate the millisecond gap before state re-renders.
* **Browser Level (Page Refresh Mid-Request):** Prevented by persisting the `X-Idempotency-Key` in `sessionStorage` so refreshing (`F5`) resends the same key rather than generating a new one.
* **Network Level (Timeout / Dropped Response):** If the server saves the order but the response drops before reaching the client, retrying sends the stored key, causing PHP to return the existing order receipt.
* **Server & Database Level (Race Conditions):** Prevented using a MySQL `UNIQUE` index on `idempotency_key`, `INSERT IGNORE`, `SELECT ... FOR UPDATE` row locking, and `SHA-256` payload hash verification.

**2. Where did AI help, and where did it make mistakes?**
* **Where it helped:** Quickly scaffolding the React, PHP (PDO), and MySQL boilerplate, structuring the `X-Idempotency-Key` header flow, and setting up atomic SQL transactions.
* **Where it fell short initially:** The first iteration relied only on React `useState` and kept the idempotency key in component memory—meaning a browser refresh (`F5`) or ultra-fast click could bypass the frontend check. Additionally, the initial backend lacked `INSERT IGNORE` for simultaneous millisecond race conditions and payload hash verification to stop quantity tampering under the same key. These gaps were resolved in the final architecture.
