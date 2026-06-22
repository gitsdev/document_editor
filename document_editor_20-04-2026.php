<?php
//error_reporting(0);
include '../../../db_conn.php';

$sql_creator = mysqli_fetch_assoc(mysqli_query($dbConn, "SELECT * FROM document_creator_list WHERE id = '".$_REQUEST['id']."'"));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="X-UA-Compatible" content="ie=edge">
    <link rel="stylesheet" href="https://maxcdn.bootstrapcdn.com/bootstrap/4.0.0/css/bootstrap.min.css" integrity="sha384-Gn5384xqQ1aoWXA+058RXPxPg6fy4IWvTNh0E263XmFcJlSAwiGgFAW/dAiS6JXm" crossorigin="anonymous">
    <link rel="stylesheet" href="https://use.fontawesome.com/releases/v5.3.1/css/all.css" integrity="sha384-mzrmE5qonljUremFsqc01SB46JvROS7bZs3IO2EmfFsd15uHvIt+Y8vEf7N7fWAU" crossorigin="anonymous">
   
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8" />        
    <title>Platinum: Document Editor</title>
    <link rel="shortcut icon" href="../assets/img/favicons/favicon.ico" />
        
        
    <link href="//maxcdn.bootstrapcdn.com/bootstrap/4.0.0/css/bootstrap.min.css" rel="stylesheet" id="bootstrap-css">
    <script src="//maxcdn.bootstrapcdn.com/bootstrap/4.0.0/js/bootstrap.min.js"></script>

</head>
<body>

<div class="container-fluid">
    <div class="row">
        <div class="col-md-12">
            <h1 class="text-center">Document Editor - <?= $sql_creator['name'] ?></h1>
            <!-- <p class="text-center">This is a placeholder for the document editor interface.</p> -->
        </div>
    </div>
    <div class="row">
        <div class="col-md-8"><iframe src="<?= $sql_creator['document_path'] ?>" width="100%"  style="height: calc(90vh);"></iframe></div>
        <div class="col-md-4">
            <form method="post" action="generate_pdf.php">
                
            <table class="table table-bordered">
                <thead>
                    <tr>
                        <th>Section</th>
                        <th>Content</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $sql_field= mysqli_query($dbConn, "SELECT * FROM document_creator_list_field WHERE document_creator_id = '".$_REQUEST['id']."' ORDER BY id ASC");
                    while($field = mysqli_fetch_assoc($sql_field)){
                    ?>
                    <tr>
                        <td><?= $field['field_name'] ?></td>
                        <td><input type="text" name="field_<?= $field['id'] ?>" class="form-control"></td>
                    </tr>
                    <?php } ?>
                </tbody>
                <tfoot>
                    <tr>
                        <td colspan="2" class="text-center">
                            <input type="hidden" name="doc_id" value="<?= $_REQUEST['id'] ?>">
                            <button type="submit" class="btn btn-primary btn-block mb-3">Generate PDF</button>
                        </td>
                    </tr>
                </tfoot>
            </table>
            </form>
        </div>
</div>
</body>
</html>