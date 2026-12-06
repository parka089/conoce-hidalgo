CREATE TABLE review_likes (
    review_id INT NOT NULL,
    voter_token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (review_id, voter_token_hash),
    FOREIGN KEY (review_id) REFERENCES reviews(id) ON DELETE CASCADE
);
