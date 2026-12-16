import React, { useState, useRef } from "react";

const STORAGE_KEY = "pending_shoe_order_key";
const API_URL = "http://localhost/idempotent-shoe-order-system/backend/order.php";

function getOrCreateIdempotencyKey() {
  let key = sessionStorage.getItem(STORAGE_KEY);
  if (!key) {
    key = crypto.randomUUID();
    sessionStorage.setItem(STORAGE_KEY, key);
  }
  return key;
}

export default function OrderCheckout() {
  const [customerName, setCustomerName] = useState("Sani Alam");
  const [isLoading, setIsLoading] = useState(false);
  const [feedback, setFeedback] = useState(null);

  // Synchronous lock to block rapid clicks before React state updates
  const inFlightRef = useRef(false);

  const placeOrder = async () => {
    if (inFlightRef.current || isLoading) return;

    inFlightRef.current = true;
    setIsLoading(true);
    setFeedback(null);

    const idempotencyKey = getOrCreateIdempotencyKey();

    try {
      const controller = new AbortController();
      const timeoutId = setTimeout(() => controller.abort(), 10000);

      const res = await fetch(API_URL, {
        method: "POST",
        headers: {
          "Content-Type": "application/json",
          "X-Idempotency-Key": idempotencyKey,
        },
        body: JSON.stringify({
          customer_name: customerName,
          product_id: 1,
          quantity: 1,
        }),
        signal: controller.signal,
      });

      clearTimeout(timeoutId);
      const data = await res.json();

      if (res.ok && data.status === "success") {
        // Clear key only after server confirms order
        sessionStorage.removeItem(STORAGE_KEY);

        setFeedback({
          type: "success",
          text: `${data.message} (Order ID: #${data.order.id}, Quantity: ${data.order.quantity} pair)`,
        });
      } else {
        setFeedback({
          type: "error",
          text: data.message || "Could not complete order.",
        });
      }
    } catch (err) {
      // Keep key in sessionStorage on timeout/network failure so retry sends the same key
      setFeedback({
        type: "warning",
        text: "Network timeout or slow connection. Click Confirm Order again safely—no duplicate order will be created.",
      });
    } finally {
      inFlightRef.current = false;
      setIsLoading(false);
    }
  };

  return (
    <div
      style={{
        maxWidth: "420px",
        margin: "40px auto",
        padding: "24px",
        backgroundColor: "#fff",
        border: "1px solid #e2e8f0",
        borderRadius: "12px",
        boxShadow: "0 4px 12px rgba(0,0,0,0.05)",
        fontFamily: "system-ui, -apple-system, sans-serif",
      }}
    >
      <h2 style={{ marginTop: 0 }}>Nike Air Zoom Pegasus</h2>
      <p style={{ color: "#475569" }}>
        Quantity: <strong>1 Pair</strong> | Price: <strong>৳4,500</strong>
      </p>

      <div style={{ marginBottom: "16px" }}>
        <label style={{ display: "block", marginBottom: "6px", fontWeight: 500 }}>
          Customer Name:
        </label>
        <input
          type="text"
          value={customerName}
          onChange={(e) => setCustomerName(e.target.value)}
          disabled={isLoading}
          style={{
            width: "100%",
            padding: "10px",
            borderRadius: "6px",
            border: "1px solid #cbd5e1",
            boxSizing: "border-box",
          }}
        />
      </div>

      <button
        onClick={placeOrder}
        disabled={isLoading}
        style={{
          width: "100%",
          padding: "12px",
          backgroundColor: isLoading ? "#94a3b8" : "#0f172a",
          color: "#fff",
          border: "none",
          borderRadius: "8px",
          fontSize: "16px",
          fontWeight: 600,
          cursor: isLoading ? "not-allowed" : "pointer",
        }}
      >
        {isLoading ? "Processing Order..." : "Confirm Order"}
      </button>

      {feedback && (
        <div
          style={{
            marginTop: "16px",
            padding: "12px",
            borderRadius: "8px",
            backgroundColor:
              feedback.type === "success"
                ? "#dcfce7"
                : feedback.type === "warning"
                ? "#fef9c3"
                : "#fee2e2",
            color: "#1e293b",
            fontSize: "14px",
          }}
        >
          {feedback.text}
        </div>
      )}
    </div>
  );
}
