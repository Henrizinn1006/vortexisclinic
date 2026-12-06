ALTER TABLE billing_orders MODIFY provider_updated_at DATETIME(6) NULL;
ALTER TABLE billing_payments MODIFY provider_updated_at DATETIME(6) NOT NULL;
