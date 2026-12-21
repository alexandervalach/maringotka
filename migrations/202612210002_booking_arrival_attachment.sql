CREATE TABLE booking_arrival_attachment (
  id smallint PRIMARY KEY CHECK (id = 1),
  document bytea NOT NULL CHECK (octet_length(document) BETWEEN 1 AND 5242880)
);
