---
title: Printing and PDFs
module: core
screens: [documents.edit, print, settings/print-formats]
---

# Printing and PDFs

## Print a document

Open the record and click **Print** (or press Ctrl+P / ⌘P on the record's page). Choose:

- **Print format:** *Standard* (made automatically from the form), or one of your company's own formats. The default is already selected.
- **Language:** any language Zanix offers, **whatever your screen language is**. For example, you can work in Kurdish and print an Arabic invoice for an Arabic-speaking customer. Labels, Yes/No and the page direction follow the print language.

Then:

- **Open print view** opens the document in a new tab. Click **Print** there to use any printer your computer can print to, or "Save as PDF".
- **Download PDF** makes a PDF file you can send, attach or keep.

Amounts are shown with the currency's usual decimals (IQD without decimals, USD with 2), but the stored amount never changes. A cancelled document prints with a **Cancelled** mark.

Every print and PDF is recorded in the document's **Activity**, with the format and language.

## Your own print formats (administrators)

**Settings → Print formats → New**:

1. Choose the **document type** and give the format a **name**.
2. Choose the **paper** (A4, A5, Letter or an 80 mm receipt) and the **orientation**.
3. Tick **Use by default** if this should be the format people get unless they choose another.
4. Edit the **template**. It starts as a copy of a simple format you can change.
5. Click **Save and preview** to see it with the newest record of that type.

### Writing a template

Templates are HTML with a few simple placeholders:

| Write | To show |
|---|---|
| `{{ doc.customer_name }}` | a field, as it's printed (names, dates, amounts) |
| `{{ label('customer_name') }}` | the field's label in the print language |
| `{{ company.name }}`, `{{ company.tax_id }}` | your company's name and tax number |
| `{{ print.doctype }}`, `{{ print.date }}` | the document type and today's date |
| `{% for row in doc.items %} … {{ row.item_name }} … {% endfor %}` | each line of a table |
| `{% if doc.notes %} … {% endif %}` | something only when a field is filled |

You can also use filters such as `upper`, `lower`, `default('—')`, `date('Y-m-d')` and `nl2br`.

For safety, templates can only use these simple features. They can't run code or include other files. If something isn't allowed, or the template has a typo, Zanix says which **line** has the problem when you save. If a saved format later can't be printed, the print page explains why, and you can still print with *Standard*.
