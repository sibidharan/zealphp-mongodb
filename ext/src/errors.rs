//! What the server said about a failed operation.
//!
//! The text of an error is not enough to act on: PHP code checks the server's
//! code (11000, 50) and the exception class. The text raised stays as it was;
//! the details wait here for the PHP library, which asks for them at once.

use std::cell::RefCell;

use bson::{doc, Document};
use ext_php_rs::prelude::*;
use mongodb::error::{Error, ErrorKind, WriteFailure};

pub struct WriteErrorAt {
    pub index: i64,
    pub code: i32,
    pub message: String,
}

pub struct Detail {
    /// The text raised, to match the details to their exception.
    pub message: String,
    /// The server's own text, as the official driver reports it.
    pub server_message: String,
    pub kind: &'static str,
    pub code: i32,
    pub write_errors: Vec<WriteErrorAt>,
    /// The server's reply, for a command.
    pub reply: Option<Document>,
}

thread_local! {
    static LAST: RefCell<Option<Detail>> = const { RefCell::new(None) };
}

/// An error on its way to PHP. Only the driver's own errors carry details.
pub trait Report: std::fmt::Display {
    fn detail(&self) -> Option<Detail> {
        None
    }
}

impl Report for String {}

impl Report for Error {
    fn detail(&self) -> Option<Detail> {
        let (kind, code, server_message, write_errors, reply) = match &*self.kind {
            ErrorKind::Command(e) => {
                let reply = self
                    .server_response()
                    .and_then(|raw| raw.to_document().ok())
                    .unwrap_or_else(|| doc! { "ok": 0.0, "errmsg": &e.message, "code": e.code, "codeName": &e.code_name });
                ("command", e.code, e.message.clone(), Vec::new(), Some(reply))
            }
            ErrorKind::Write(WriteFailure::WriteError(e)) => {
                let at = WriteErrorAt { index: 0, code: e.code, message: e.message.clone() };
                ("write", e.code, e.message.clone(), vec![at], None)
            }
            ErrorKind::Write(WriteFailure::WriteConcernError(e)) => {
                ("write", e.code, e.message.clone(), Vec::new(), None)
            }
            ErrorKind::InsertMany(e) => {
                let list: Vec<WriteErrorAt> = e
                    .write_errors
                    .iter()
                    .flatten()
                    .map(|w| WriteErrorAt { index: w.index as i64, code: w.code, message: w.message.clone() })
                    .collect();
                let (code, text) = match (list.first(), &e.write_concern_error) {
                    (Some(w), _) => (w.code, w.message.clone()),
                    (None, Some(w)) => (w.code, w.message.clone()),
                    (None, None) => (0, self.to_string()),
                };
                ("write", code, text, list, None)
            }
            ErrorKind::Authentication { .. } => ("authentication", 0, self.to_string(), Vec::new(), None),
            ErrorKind::ServerSelection { .. } => ("server_selection", 0, self.to_string(), Vec::new(), None),
            ErrorKind::Io(_) | ErrorKind::ConnectionPoolCleared { .. } => ("connection", 0, self.to_string(), Vec::new(), None),
            _ => return None,
        };
        Some(Detail { message: self.to_string(), server_message, kind, code, write_errors, reply })
    }
}

/// Before every operation, so that nobody reads an older one's details.
pub fn clear() {
    LAST.with(|last| *last.borrow_mut() = None);
}

pub fn remember(e: impl Report) -> String {
    let detail = e.detail();
    LAST.with(|last| *last.borrow_mut() = detail);
    e.to_string()
}

pub fn take() -> Option<Detail> {
    LAST.with(|last| last.borrow_mut().take())
}

/// The exception PHP sees, with the server's code when there is one.
pub fn to_php(message: String) -> PhpException {
    let code = LAST.with(|last| last.borrow().as_ref().filter(|d| d.message == message).map_or(0, |d| d.code));
    PhpException::new(message, code, ext_php_rs::zend::ce::exception())
}
