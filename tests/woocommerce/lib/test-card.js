// Test-only card expiry. Keep successful payment fixtures valid as time advances.
export const futureExpiryDate = (now = new Date()) =>
  `12/${String(now.getUTCFullYear() + 2).slice(-2)}`;
