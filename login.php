
<?php
session_start();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Maseno University Unit Registration Portal</title>

<link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">

<style>

*{
margin:0;
padding:0;
box-sizing:border-box;
font-family:'Poppins',sans-serif;
}

body{
height:100vh;
overflow:hidden;
display:flex;
}

/* LEFT PANEL */

.left-panel{
width:55%;
background:linear-gradient(135deg,#00121f,#002c45,#00121f);
color:white;
padding:40px;
display:flex;
flex-direction:column;
}

.logo-area{
display:flex;
align-items:center;
gap:15px;
}

.logo-area img{
width:80px;
height:80px;
border-radius:50%;
background:white;
padding:5px;
}

.university-text h2{
font-size:20px;
font-weight:700;
}

.university-text p{
font-size:14px;
opacity:.8;
}

/* CENTER CONTENT */

.hero{
flex:1;
display:flex;
align-items:center;
}

.hero-box{
background:rgba(0,0,0,.35);
border:1px solid rgba(255,255,255,.08);
border-radius:20px;
padding:35px;
max-width:600px;
}

.hero-box h1{
font-size:60px;
line-height:1.1;
margin-bottom:15px;
}

.hero-box span{
color:#f4a000;
}

.hero-box p{
font-size:18px;
opacity:.9;
}

.features{
display:flex;
gap:15px;
}

.feature{
flex:1;
background:rgba(255,255,255,.08);
border:1px solid rgba(255,255,255,.08);
border-radius:12px;
padding:15px;
font-size:14px;
}

/* RIGHT PANEL */

.right-panel{
width:45%;
background:#f4f5f7;
display:flex;
justify-content:center;
align-items:center;
}

.login-wrapper{
width:400px;
}

.welcome{
text-align:center;
margin-bottom:25px;
}

.welcome h1{
color:#14a8e5;
font-size:42px;
font-weight:700;
}

.welcome p{
color:#444;
font-size:14px;
}

.login-card{
background:white;
padding:25px;
border-radius:12px;
box-shadow:0 4px 20px rgba(0,0,0,.08);
}

.info{
background:#eef8ff;
border-left:4px solid #14a8e5;
padding:12px;
font-size:13px;
margin-bottom:20px;
border-radius:5px;
color:#333;
}

.error{
background:#ffebee;
color:#c62828;
padding:12px;
border-radius:8px;
margin-bottom:15px;
font-size:14px;
}

label{
display:block;
margin-bottom:8px;
font-size:14px;
font-weight:600;
color:#333;
}

input{
width:100%;
padding:14px;
border:1px solid #ddd;
border-radius:8px;
outline:none;
}

input:focus{
border-color:#14a8e5;
}

/* PASSWORD */

.password-wrapper{
position:relative;
margin-bottom:18px;
}

.password-wrapper input{
padding-right:50px;
}

.toggle-password{
position:absolute;
right:15px;
top:50%;
transform:translateY(-50%);
cursor:pointer;
font-size:18px;
color:#666;
}

.toggle-password:hover{
color:#14a8e5;
}

button{
width:100%;
padding:14px;
border:none;
border-radius:8px;
background:#14a8e5;
color:white;
font-size:16px;
cursor:pointer;
font-weight:600;
}

button:hover{
background:#0d98d2;
}

.footer{
margin-top:25px;
text-align:center;
font-size:12px;
color:#999;
}

@media(max-width:900px){

.left-panel{
display:none;
}

.right-panel{
width:100%;
}

}

</style>
</head>

<body>

<div class="left-panel">

<div class="logo-area">

<img src="images/logo.jpg" alt="Maseno University Logo">>

<div class="university-text">
<h2>Maseno University</h2>
<p>Fountain of Excellence</p>
</div>

</div>

<div class="hero">

<div class="hero-box">

<h1>
Student
<span>Unit Registration</span>
</h1>

<p>
Register semester units, verify fee eligibility and manage your academic records through the Maseno University eLearning Portal.
</p>

</div>

</div>

<div class="features">

<div class="feature">
✓ Online Unit Registration
</div>

<div class="feature">
✓ Fee Balance Management
</div>

<div class="feature">
✓ Secure Portal Access
</div>

</div>

</div>

<div class="right-panel">

<div class="login-wrapper">

<div class="welcome">
<h1>Welcome Back</h1>
<p>Maseno University eLearning Portal</p>
</div>

<div class="login-card">

<div class="info">
Students should use reg number with ID number or phone number as password.
</div>

<?php if(isset($_SESSION['error'])){ ?>

<div class="error">
<?= $_SESSION['error']; ?>
</div>

<?php unset($_SESSION['error']); } ?>

<?php if(isset($_GET['timeout'])){ ?>

<div class="error">
Your session expired after 5 minutes of inactivity. Please sign in again.
</div>

<?php } ?>

<form action="authenticate.php" method="post">

<label>Reg Number</label>

<input
type="text"
name="username"
placeholder="Reg Number"
required
style="margin-bottom:18px;"
>

<label>ID / Phone Number</label>

<div class="password-wrapper">

<input
type="password"
name="password"
id="password"
placeholder="ID / Phone Number"
required
>

<span
class="toggle-password"
onclick="togglePassword()"
id="eyeIcon"
>
👁
</span>

</div>

<button type="submit">
Sign In
</button>

</form>

</div>

<div class="footer">
© <?php echo date('Y'); ?> Maseno University. All Rights Reserved.
</div>

</div>

</div>

<script>

function togglePassword(){

let password =
document.getElementById("password");

let eye =
document.getElementById("eyeIcon");

if(password.type === "password"){

password.type = "text";
eye.innerHTML = "🙈";

}else{

password.type = "password";
eye.innerHTML = "👁";

}

}

</script>

</body>
</html>
```
