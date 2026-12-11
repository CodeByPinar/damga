-- Kamu SM zaman damgası kipi.
ALTER TABLE stamps MODIFY mode ENUM('local','rfc3161','kamusm') NOT NULL;
