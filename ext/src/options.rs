//! Operation options, read from the PHP options array.
//!
//! An option given by the caller reaches the server. A value of the wrong type
//! is an error: ignored, it is a query that quietly does something else.

use bson::{Bson, Document};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};
use mongodb::options::{Collation, Hint};
use std::time::Duration;

use crate::bson_convert;

pub struct Opts<'a>(Option<&'a ZendHashTable>);

impl<'a> Opts<'a> {
    pub fn new(opts: Option<&'a Zval>) -> Self {
        Opts(opts.and_then(|z| z.array()))
    }

    /// null means "not given", as in the official library.
    fn get(&self, key: &str) -> Option<&'a Zval> {
        self.0?.get(key).filter(|v| !v.is_null())
    }

    pub fn flag(&self, key: &str) -> PhpResult<Option<bool>> {
        self.get(key).map(|v| v.bool().ok_or_else(|| wrong(key, "a boolean"))).transpose()
    }

    pub fn unsigned(&self, key: &str) -> PhpResult<Option<u64>> {
        self.get(key)
            .map(|v| {
                v.long()
                    .and_then(|n| u64::try_from(n).ok())
                    .ok_or_else(|| wrong(key, "an integer of 0 or more"))
            })
            .transpose()
    }

    /// 0 is allowed: an empty first batch.
    pub fn batch_size(&self) -> PhpResult<Option<u32>> {
        self.unsigned("batchSize")?
            .map(|n| u32::try_from(n).map_err(|_| wrong("batchSize", "a 32-bit integer")))
            .transpose()
    }

    pub fn millis(&self, key: &str) -> PhpResult<Option<Duration>> {
        Ok(self.unsigned(key)?.map(Duration::from_millis))
    }

    pub fn document(&self, key: &str) -> PhpResult<Option<Document>> {
        self.get(key)
            .map(|v| bson_convert::php_to_doc(v).map_err(|_| wrong(key, "a document")))
            .transpose()
    }

    pub fn documents(&self, key: &str) -> PhpResult<Option<Vec<Document>>> {
        self.get(key)
            .map(|v| bson_convert::php_to_pipeline(v).map_err(|_| wrong(key, "a list of documents")))
            .transpose()
    }

    pub fn comment(&self) -> PhpResult<Option<Bson>> {
        match self.get("comment") {
            Some(v) => match v.str() {
                Some(text) => Ok(Some(Bson::String(text.to_string()))),
                None => Ok(self.document("comment")?.map(Bson::Document)),
            },
            None => Ok(None),
        }
    }

    pub fn collation(&self) -> PhpResult<Option<Collation>> {
        self.document("collation")?
            .map(|d| bson::from_document(d).map_err(|e| PhpException::default(format!("Invalid \"collation\" option: {e}"))))
            .transpose()
    }

    /// An index name, or its key document.
    pub fn hint(&self) -> PhpResult<Option<Hint>> {
        match self.get("hint") {
            Some(v) => match v.str() {
                Some(name) => Ok(Some(Hint::Name(name.to_string()))),
                None => Ok(self.document("hint")?.map(Hint::Keys)),
            },
            None => Ok(None),
        }
    }
}

fn wrong(key: &str, expected: &str) -> PhpException {
    PhpException::default(format!("Expected \"{key}\" option to be {expected}"))
}
