-- Include existing booking extras in gift voucher campaigns. Existing campaigns are unchanged.
ALTER TABLE voucher_campaigns
  ADD COLUMN includes_breakfast boolean NOT NULL DEFAULT false,
  ADD COLUMN includes_romance boolean NOT NULL DEFAULT false;
